<?php

namespace Illuminate\Tests\Database;

use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Connection;
use Illuminate\Database\Connectors\ConnectionFactory;
use Illuminate\Database\Connectors\MySqlConnector;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Grammar;
use Illuminate\Database\Migrations\DatabaseMigrationRepository;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Database\MySqlConnection;
use Illuminate\Events\Dispatcher;
use Illuminate\Filesystem\Filesystem;
use PDO;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;

class DatabaseManagedPreparedReadsTest extends TestCase
{
    public function testConnectionConfigurationEnablesPreparedReadsWithoutEnvironment()
    {
        $factory = new ConnectionFactory(new Container);

        $enabled = $factory->make(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'prepared_reads' => true]);
        $joins = $factory->make(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'join_statements' => true]);
        $disabled = $factory->make(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'prepared_reads' => false]);

        $this->assertTrue($enabled->wantsPreparedReads());
        $this->assertTrue($enabled->wantsPreparedJoins());
        $this->assertFalse($joins->wantsPreparedReads());
        $this->assertTrue($joins->wantsPreparedJoins());
        $this->assertFalse($disabled->wantsPreparedReads());
    }

    public function testConnectionConfigurationTakesPrecedenceOverEnvironment()
    {
        $key = 'FASTLARA_PREPARED_READS';
        $previousEnv = $_ENV[$key] ?? null;
        $previousServer = $_SERVER[$key] ?? null;
        $_ENV[$key] = $_SERVER[$key] = '1';

        try {
            $factory = new ConnectionFactory(new Container);

            $this->assertTrue($factory->make(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''])->wantsPreparedReads());
            $this->assertFalse($factory->make([
                'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'prepared_reads' => false,
            ])->wantsPreparedReads());
        } finally {
            if ($previousEnv === null) {
                unset($_ENV[$key]);
            } else {
                $_ENV[$key] = $previousEnv;
            }

            if ($previousServer === null) {
                unset($_SERVER[$key]);
            } else {
                $_SERVER[$key] = $previousServer;
            }
        }
    }

    public function testPreparedReadsAreOnByDefaultUnderOctaneUnlessDisabled()
    {
        $key = 'LARAVEL_OCTANE';
        $previousEnv = $_ENV[$key] ?? null;
        $previousServer = $_SERVER[$key] ?? null;
        $_ENV[$key] = $_SERVER[$key] = '1';

        try {
            $factory = new ConnectionFactory(new Container);
            $base = ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''];

            $this->assertTrue($factory->make($base)->wantsPreparedReads());
            $this->assertFalse($factory->make($base + ['prepared_reads' => false])->wantsPreparedReads());

            unset($_ENV[$key], $_SERVER[$key]);

            $this->assertFalse($factory->make($base)->wantsPreparedReads());
        } finally {
            foreach (['_ENV' => $previousEnv, '_SERVER' => $previousServer] as $name => $value) {
                if ($value === null) {
                    unset($GLOBALS[$name][$key]);
                } else {
                    $GLOBALS[$name][$key] = $value;
                }
            }
        }
    }

    public function testPreparedReadLimitDefaultsToSixteenAndIsConfigurable()
    {
        $factory = new ConnectionFactory(new Container);
        $cache = new ReflectionProperty(Connection::class, 'preparedReadStatements');

        $default = $factory->make(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'prepared_reads' => true]);
        $small = $factory->make([
            'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'prepared_reads' => true, 'prepared_reads_limit' => 3,
        ]);

        foreach ([$default, $small] as $connection) {
            $connection->statement('create table items (id integer primary key)');

            for ($limit = 1; $limit <= 20; $limit++) {
                $connection->table('items')->where('id', '>', 0)->limit($limit)->get();
            }
        }

        $this->assertCount(16, $cache->getValue($default));
        $this->assertCount(3, $cache->getValue($small));
    }

    public function testDmlAndTransactionsKeepPreparedReadsWhileStatementsClearThem()
    {
        $connection = (new ConnectionFactory(new Container))->make([
            'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'prepared_reads' => true,
        ]);
        $cache = new ReflectionProperty(Connection::class, 'preparedReadStatements');

        $connection->statement('create table items (id integer primary key, status text)');
        $connection->table('items')->where('id', 1)->first();
        $this->assertCount(1, $cache->getValue($connection));

        $id = $connection->table('items')->insertGetId(['status' => 'a']);
        $connection->table('items')->where('id', $id)->update(['status' => 'b']);
        $connection->transaction(fn () => $connection->table('items')->where('id', 99)->delete());
        $connection->beginTransaction();
        $connection->table('items')->insert(['status' => 'rolled back']);
        $connection->rollBack();
        $connection->select('select 1');

        $this->assertCount(1, $cache->getValue($connection));
        $this->assertSame('b', $connection->table('items')->where('id', $id)->first()->status);
        $this->assertSame(0, $connection->table('items')->where('status', 'rolled back')->count());
        $this->assertTrue($connection->wantsPreparedReads());

        $connection->statement('create index items_status on items (status)');
        $this->assertSame([], $cache->getValue($connection));

        $connection->table('items')->where('id', 1)->first();
        $connection->unprepared('select 1');
        $this->assertSame([], $cache->getValue($connection));
    }

    public function testReconnectingThroughTheManagerReenablesPreparedReads()
    {
        $capsule = new Capsule;
        $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'prepared_reads' => true]);
        $capsule->setEventDispatcher(new Dispatcher(new Container));
        $connection = $capsule->getConnection();
        $cache = new ReflectionProperty(Connection::class, 'preparedReadStatements');

        $connection->statement('create table items (id integer primary key)');
        $connection->table('items')->where('id', 1)->first();
        $this->assertCount(1, $cache->getValue($connection));

        $connection->disconnect();
        $this->assertSame([], $cache->getValue($connection));

        $connection->statement('create table items (id integer primary key)');
        $connection->table('items')->where('id', 1)->first();
        $this->assertCount(1, $cache->getValue($connection));
        $this->assertTrue($connection->wantsPreparedReads());
    }

    public function testFullWrapCachesAreResetInsteadOfFrozen()
    {
        $connection = (new ConnectionFactory(new Container))->make(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        $grammar = $connection->getQueryGrammar();
        $columns = new ReflectionProperty(Grammar::class, 'wrappedColumnCache');
        $tables = new ReflectionProperty(Grammar::class, 'wrappedTableCache');

        for ($i = 0; $i < 1500; $i++) {
            $this->assertSame('"wrap_cache_column_'.$i.'"', $grammar->wrap('wrap_cache_column_'.$i));
            $this->assertSame('"wrap_cache_table_'.$i.'"', $grammar->wrapTable('wrap_cache_table_'.$i));
        }

        $this->assertLessThanOrEqual(512, count($columns->getValue()));
        $this->assertLessThanOrEqual(256, count($tables->getValue()));
        $this->assertArrayHasKey('"wrap_cache_column_1499', $columns->getValue());
        $this->assertArrayHasKey('"wrap_cache_table_1499', $tables->getValue());
    }

    public function testDefaultConnectionFollowsRuntimeConfigurationAndRebinding()
    {
        $container = new Container;
        $container->instance('config', new Repository(['database' => ['default' => 'first']]));
        $manager = new DatabaseManager($container, new ConnectionFactory($container));

        $this->assertSame('first', $manager->getDefaultConnection());

        $container['config']->set('database.default', 'second');
        $this->assertSame('second', $manager->getDefaultConnection());

        $container->instance('config', new Repository(['database' => ['default' => 'third']]));
        $this->assertSame('third', $manager->getDefaultConnection());

        $other = new Container;
        $other->instance('config', new Repository(['database' => ['default' => 'fourth']]));
        $manager->setApplication($other);
        $this->assertSame('fourth', $manager->getDefaultConnection());
    }

    public function testMySqlIgnoresSingleRoundTripReadsAndKeepsTheDsn()
    {
        // pdo_mysql cannot emulate a single statement, so the option is PostgreSQL only.
        $this->assertFalse($this->singleRoundTripReads(new MySqlConnection(fn () => null, 'app', '', [
            'single_round_trip_reads' => true, 'charset' => 'utf8mb4',
        ])));

        $connector = new class extends MySqlConnector
        {
            public array $dsns = [];

            public function createConnection($dsn, array $config, array $options)
            {
                $this->dsns[] = $dsn;

                return new ManagedPreparedReadsTestPDO;
            }
        };

        $connector->connect(['host' => 'db', 'database' => 'app', 'charset' => 'utf8mb4', 'single_round_trip_reads' => true]);

        $this->assertSame(['mysql:host=db;dbname=app'], $connector->dsns);
    }

    public function testSchemaChangesThroughRawPdoOrRawSelectsAreNotServedFromStaleStatements()
    {
        [$connection, $other, $file] = $this->connectionsToTheSameFile();
        $cache = new ReflectionProperty(Connection::class, 'preparedReadStatements');

        try {
            $read = fn () => (array) $connection->table('users')->where('id', 1)->first();

            $this->assertSame(['id' => 1, 'name' => 'a', 'age' => 3], $read());

            // Public PDO access clears the cache on every call, framework writes do not.
            $connection->table('users')->where('id', 1)->update(['age' => 3]);
            $connection->table('users')->insertGetId(['id' => 2, 'name' => 'b', 'age' => 4]);
            $this->assertCount(1, $cache->getValue($connection));

            $connection->getPdo()->exec('alter table users rename column name to title');
            $this->assertSame([], $cache->getValue($connection));
            $this->assertSame(['id' => 1, 'title' => 'a', 'age' => 3], $read());

            $connection->getReadPdo()->exec('alter table users rename column title to label');
            $this->assertSame(['id' => 1, 'label' => 'a', 'age' => 3], $read());
            $this->assertTrue($connection->wantsPreparedReads());

            // DDL, PRAGMA and other non-select statements sent through select() or cursor() clear the cache.
            $connection->select('alter table users rename column label to nick');
            $this->assertSame(['id' => 1, 'nick' => 'a', 'age' => 3], $read());

            foreach ($connection->cursor('alter table users rename column nick to handle') as $row) {
                //
            }
            $this->assertSame(['id' => 1, 'handle' => 'a', 'age' => 3], $read());

            $connection->select('pragma table_info(users)');
            $this->assertSame([], $cache->getValue($connection));

            // Plain selects, including those led by a WITH clause, keep it.
            $read();
            $connection->select('select 1');
            $connection->select('with numbers as (select 1 as n) select n from numbers');
            $this->assertCount(1, $cache->getValue($connection));
        } finally {
            $connection->disconnect();
            $other->disconnect();
            @unlink($file);
        }
    }

    public function testSchemaChangesFromAnotherConnectionAreBoundedByTheCacheAge()
    {
        [$connection, $other, $file] = $this->connectionsToTheSameFile();
        $cachedAt = new ReflectionProperty(Connection::class, 'preparedReadsCachedAt');

        try {
            $read = fn () => (array) $connection->table('users')->where('id', 1)->first();
            $this->assertSame(['id' => 1, 'name' => 'a', 'age' => 3], $read());

            // Same number of columns, different names: a migration run by another process.
            $other->statement('alter table users drop column age');
            $other->statement('alter table users add column score integer default 7');

            // Once the cache is older than prepared_reads_ttl (300 seconds by default) it is renewed.
            $cachedAt->setValue($connection, time() - 300);
            $this->assertSame(['id' => 1, 'name' => 'a', 'score' => 7], $read());

            $other->statement('alter table users rename column score to points');
            $connection->flushPreparedReads();
            $this->assertSame(['id' => 1, 'name' => 'a', 'points' => 7], $read());
        } finally {
            $connection->disconnect();
            $other->disconnect();
            @unlink($file);
        }
    }

    public function testPreparedReadTtlIsConfigurable()
    {
        $factory = new ConnectionFactory(new Container);
        $ttl = new ReflectionProperty(Connection::class, 'preparedReadTtl');

        $this->assertSame(300, $ttl->getValue($factory->make(['driver' => 'sqlite', 'database' => ':memory:', 'prepared_reads' => true])));
        $this->assertSame(0, $ttl->getValue($factory->make([
            'driver' => 'sqlite', 'database' => ':memory:', 'prepared_reads' => true, 'prepared_reads_ttl' => 0,
        ])));
        $this->assertSame(60, $ttl->getValue($factory->make([
            'driver' => 'sqlite', 'database' => ':memory:', 'prepared_reads' => true, 'prepared_reads_ttl' => '60',
        ])));
    }

    public function testMigrationsClearThePreparedReadsOfEveryResolvedConnection()
    {
        $file = tempnam(sys_get_temp_dir(), 'fastlara');
        $capsule = new Capsule;
        $capsule->addConnection(['driver' => 'sqlite', 'database' => $file, 'prefix' => '', 'prepared_reads' => true]);
        $capsule->addConnection(['driver' => 'sqlite', 'database' => $file, 'prefix' => '', 'prepared_reads' => true], 'other');
        $connection = $capsule->getConnection();
        $other = $capsule->getConnection('other');
        $cache = new ReflectionProperty(Connection::class, 'preparedReadStatements');

        try {
            $connection->statement('create table users (id integer primary key, name text)');
            $connection->table('users')->where('id', 1)->first();
            $other->table('users')->where('id', 1)->first();

            $manager = $capsule->getDatabaseManager();
            $migrator = new Migrator(new DatabaseMigrationRepository($manager, 'migrations'), $manager, new Filesystem);
            $migration = new class
            {
                public function up()
                {
                    //
                }
            };

            (new ReflectionMethod($migrator, 'runMethod'))->invoke($migrator, $connection, $migration, 'up');

            $this->assertSame([], $cache->getValue($connection));
            $this->assertSame([], $cache->getValue($other));
        } finally {
            $connection->disconnect();
            $other->disconnect();
            @unlink($file);
        }
    }

    /**
     * @return array{Connection, Connection, string}
     */
    private function connectionsToTheSameFile(): array
    {
        $file = tempnam(sys_get_temp_dir(), 'fastlara');
        $factory = new ConnectionFactory(new Container);
        $config = ['driver' => 'sqlite', 'database' => $file, 'prefix' => '', 'prepared_reads' => true];
        $connection = $factory->make($config);
        $other = $factory->make($config);

        $connection->statement('create table users (id integer primary key, name text, age integer)');
        $connection->table('users')->insert(['id' => 1, 'name' => 'a', 'age' => 3]);

        return [$connection, $other, $file];
    }

    private function singleRoundTripReads(Connection $connection): bool
    {
        return (new ReflectionProperty(Connection::class, 'singleRoundTripReads'))->getValue($connection);
    }
}

class ManagedPreparedReadsTestPDO extends PDO
{
    public function __construct()
    {
        //
    }

    public function exec($statement): int|false
    {
        return 0;
    }
}
