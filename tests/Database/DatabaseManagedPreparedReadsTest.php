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
use Illuminate\Database\MySqlConnection;
use Illuminate\Events\Dispatcher;
use PDO;
use PHPUnit\Framework\TestCase;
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

    public function testMySqlSingleRoundTripReadsRequireCharsetAndAddItToTheDsn()
    {
        $this->assertFalse($this->singleRoundTripReads(new MySqlConnection(fn () => null, 'app', '', [])));
        $this->assertFalse($this->singleRoundTripReads(new MySqlConnection(fn () => null, 'app', '', ['single_round_trip_reads' => true])));
        $this->assertTrue($this->singleRoundTripReads(new MySqlConnection(fn () => null, 'app', '', [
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

        $base = ['host' => 'db', 'database' => 'app', 'charset' => 'utf8mb4'];
        $connector->connect($base);
        $connector->connect($base + ['single_round_trip_reads' => true]);

        $this->assertSame([
            'mysql:host=db;dbname=app',
            'mysql:host=db;dbname=app;charset=utf8mb4',
        ], $connector->dsns);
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
