<?php

namespace Illuminate\Tests\Database;

use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\QueryException;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Date;
use Illuminate\Tests\Database\Concerns\RestoresConnectionResolver;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;

class DatabaseEloquentTemplateHydrationTest extends TestCase
{
    use RestoresConnectionResolver;

    private $previousContainer;

    private $previousDispatcher;

    private $timezone;

    protected function setUp(): void
    {
        $this->previousContainer = Container::getInstance();
        $this->previousDispatcher = Model::getEventDispatcher();
        $this->timezone = date_default_timezone_get();

        $this->useInMemoryConnection();
        $this->useHydrationMode('object');
        Model::unsetEventDispatcher();
        Model::flushHydrationTemplates();
        TemplateHydrationCastsMethodModel::$castCalls = 0;
        TemplateHydrationCastsMethodModel::$stringViews = false;
    }

    protected function tearDown(): void
    {
        date_default_timezone_set($this->timezone);
        Container::setInstance($this->previousContainer);
        $this->previousDispatcher
            ? Model::setEventDispatcher($this->previousDispatcher)
            : Model::unsetEventDispatcher();
        Model::preventLazyLoading(false);
        Model::flushHydrationTemplates();
        Builder::flushHydrationMode();
    }

    private function useHydrationMode(string $mode): void
    {
        $container = new Container;
        $container->instance('config', new Repository(['database' => ['eloquent_hydration' => $mode]]));
        Container::setInstance($container);
    }

    private function rows(): array
    {
        return [
            3 => ['id' => 1, 'title' => 'first', 'views' => '5', 'meta' => '{"a":1}', 'deleted_at' => null, 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-02 00:00:00'],
            7 => (object) ['id' => '2', 'title' => 'second', 'views' => null, 'meta' => null, 'deleted_at' => '2026-02-01 00:00:00', 'created_at' => '2026-01-03 00:00:00', 'updated_at' => '2026-01-03 00:00:00'],
        ];
    }

    public function testModelsThatOnlyCustomizeAttributesAreHydratedFromATemplate()
    {
        foreach ([
            new TemplateHydrationCastsMethodModel,
            new TemplateHydrationAccessorModel,
            new TemplateHydrationSoftDeletesModel,
            new TemplateHydrationUuidModel,
            new TemplateHydrationBootedModel,
        ] as $model) {
            $model->setConnection('default');

            $expected = array_map(fn ($row) => $model->newFromBuilder($row), $this->rows());
            $actual = Model::hydrateScalarBatch($model, $this->rows());

            $this->assertNotNull($actual, $model::class);
            $this->assertEquals($expected, $actual, $model::class);
            $this->assertSame([3, 7], array_keys($actual));
            $this->assertNotSame($actual[3], $actual[7]);

            $actual[3]->title = 'changed';
            $this->assertSame('first', $actual[3]->getRawOriginal('title'));
            $this->assertSame('second', $actual[7]->getRawOriginal('title'));
            $this->assertFalse($actual[7]->isDirty());
        }
    }

    public function testModelsThatCustomizeInitializationAreNotHydratedFromATemplate()
    {
        foreach ([
            new TemplateHydrationConstructorModel,
            new TemplateHydrationCloneModel,
            new TemplateHydrationNewFromBuilderModel,
            new TemplateHydrationInitializerModel,
            new TemplateHydrationFillModel,
        ] as $model) {
            $this->assertNull(Model::hydrateScalarBatch($model, $this->rows()), $model::class);

            $models = $model->newQuery()->hydrate($this->rows());
            $this->assertSame([3 => 1, 7 => 2], $models->modelKeys());
        }

        $this->assertSame('built', (new TemplateHydrationNewFromBuilderModel)->newQuery()->hydrate($this->rows())[3]->marker);
    }

    public function testSingleRowUsesTheTemplateAndKeepsModelDefaults()
    {
        Model::preventLazyLoading();

        $model = new TemplateHydrationCastsMethodModel;
        $single = $model->newQuery()->hydrate(['only' => ['id' => 9, 'views' => '3']]);

        $this->assertSame(['only'], array_keys($single->all()));
        $this->assertFalse($single['only']->preventsLazyLoading);
        $this->assertSame(3, $single['only']->views);
        $this->assertTrue($single['only']->exists);

        $many = $model->newQuery()->hydrate([['id' => 1], ['id' => 2]]);
        $this->assertTrue($many[0]->preventsLazyLoading);
        $this->assertTrue($many[1]->preventsLazyLoading);

        $this->assertSame([], $model->newQuery()->hydrate([])->all());
    }

    public function testTemplateIsReusedBetweenQueriesAndRebuiltWhenTheQueryChangesTheModel()
    {
        $model = new TemplateHydrationCastsMethodModel;
        $rows = [['id' => 1, 'views' => '5', 'title' => '7']];

        $model->newQuery()->hydrate($rows);
        $calls = TemplateHydrationCastsMethodModel::$castCalls;

        // Only the model the builder creates for the query runs casts() now.
        $this->assertSame(5, $model->newQuery()->hydrate($rows)[0]->views);
        $this->assertSame($calls + 1, TemplateHydrationCastsMethodModel::$castCalls);

        $withCasts = TemplateHydrationCastsMethodModel::query()->withCasts(['title' => 'integer'])->hydrate($rows);
        $this->assertSame(7, $withCasts[0]->title);
        $this->assertSame('7', $model->newQuery()->hydrate($rows)[0]->title);

        $other = (new TemplateHydrationCastsMethodModel)->setTable('archive')->setConnection('second');
        $hydrated = Model::hydrateScalarBatch($other, $rows)[0];
        $this->assertSame('archive', $hydrated->getTable());
        $this->assertSame('second', $hydrated->getConnectionName());
        $this->assertSame('template_posts', $model->newQuery()->hydrate($rows)[0]->getTable());

        // casts() may depend on runtime state. A cached template must not outlive it.
        TemplateHydrationCastsMethodModel::$stringViews = true;
        $this->assertSame('5', TemplateHydrationCastsMethodModel::query()->hydrate($rows)[0]->views);
        $this->assertSame('5', TemplateHydrationCastsMethodModel::query()->hydrate([$rows[0], $rows[0]])[1]->views);
        TemplateHydrationCastsMethodModel::$stringViews = false;
        $this->assertSame(5, TemplateHydrationCastsMethodModel::query()->hydrate($rows)[0]->views);
    }

    public function testRetrievedEventsAreDispatchedForEveryModel()
    {
        $dispatcher = new Dispatcher;
        Model::setEventDispatcher($dispatcher);
        $model = new TemplateHydrationAccessorModel;

        $this->assertCount(2, $model->newQuery()->hydrate($this->rows()));

        $seen = [];
        $dispatcher->listen('eloquent.retrieved: '.$model::class, function ($retrieved) use (&$seen) {
            $seen[] = $retrieved->id;
            $retrieved->setAttribute('seen', true);
        });

        $models = $model->newQuery()->hydrate($this->rows());
        $single = $model->newQuery()->hydrate([['id' => 5]]);

        $this->assertSame([1, 2, 5], $seen);
        $this->assertTrue($models[3]->seen);
        $this->assertTrue($models[3]->isDirty('seen'));
        $this->assertTrue($single[0]->seen);

        TemplateHydrationRetrievedEvent::$ids = [];
        (new TemplateHydrationDispatchesEventsModel)->newQuery()->hydrate($this->rows());
        $this->assertSame([1, 2], TemplateHydrationRetrievedEvent::$ids);
    }

    public function testOffModeHydratesEveryRowThroughNewFromBuilder()
    {
        $model = new TemplateHydrationCastsMethodModel;
        $rows = [['id' => 1], ['id' => 2], ['id' => 3]];

        $model->newQuery()->hydrate($rows);
        $calls = TemplateHydrationCastsMethodModel::$castCalls;
        $model->newQuery()->hydrate($rows);
        $this->assertSame($calls + 1, TemplateHydrationCastsMethodModel::$castCalls);

        $this->useHydrationMode('off');
        $calls = TemplateHydrationCastsMethodModel::$castCalls;
        $this->assertSame([1, 2, 3], $model->newQuery()->hydrate($rows)->modelKeys());
        $this->assertSame($calls + 4, TemplateHydrationCastsMethodModel::$castCalls);
    }

    public function testHydrationModeFollowsRuntimeConfigurationChanges()
    {
        $resolve = new ReflectionMethod(Builder::class, 'hydrationMode');
        $config = Container::getInstance()->make('config');

        $this->assertSame('object', $resolve->invoke(null));

        $config->set('database.eloquent_hydration', 'scalar');
        $this->assertSame('scalar', $resolve->invoke(null));

        Builder::flushHydrationMode();
        $this->assertSame('scalar', $resolve->invoke(null));

        $this->useHydrationMode('off');
        $this->assertSame('off', $resolve->invoke(null));

        Container::getInstance()->make('config')->set('database.eloquent_hydration', 'object');
        $this->assertSame('object', $resolve->invoke(null));

        // A missing value falls back to the environment default.
        Container::getInstance()->make('config')->set('database.eloquent_hydration', null);
        $this->assertSame('object', $resolve->invoke(null));

        // A configuration repository bound later is found once the resolved mode is flushed.
        $config = new Repository(['database' => ['eloquent_hydration' => 'scalar']]);
        Container::getInstance()->instance('config', $config);
        Model::clearBootedModels();
        $this->assertSame('scalar', $resolve->invoke(null));
    }

    public function testAttributesWithoutAnAccessorAreReadDirectlyOnModelsWithAccessors()
    {
        $model = new TemplateHydrationAccessorModel;
        $model->setDateFormat('Y-m-d H:i:s');
        $model->setRawAttributes(['id' => '4', 'title' => 'hello', 'views' => '12', 'plain' => 'raw', 'full_name' => 'x', 'created_at' => '2026-01-01 00:00:00']);

        $this->assertSame(4, $model->id);
        $this->assertSame(12, $model->views);
        $this->assertSame('raw', $model->plain);
        $this->assertSame('HELLO', $model->title);
        $this->assertSame('legacy:x', $model->full_name);
        $this->assertInstanceOf(Carbon::class, $model->created_at);

        $direct = (new ReflectionProperty(Model::class, 'directReadKeys'))->getValue()[$model::class];
        $this->assertTrue($direct['id']);
        $this->assertTrue($direct['views']);
        $this->assertTrue($direct['plain']);
        $this->assertFalse($direct['title']);
        $this->assertFalse($direct['full_name']);

        // Instance settings always win over what the class declares.
        $model->mergeCasts(['views' => 'string', 'plain' => TemplateHydrationUpperCast::class]);
        $this->assertSame('12', $model->views);
        $this->assertSame('RAW', $model->plain);

        $model->setKeyType('string');
        $this->assertSame('4', $model->id);
        $model->setKeyType('int')->setIncrementing(false);
        $this->assertSame('4', $model->id);

        $model->timestamps = false;
        $this->assertSame('2026-01-01 00:00:00', $model->created_at);
    }

    public function testOverriddenReadMethodsAreAlwaysHonored()
    {
        $model = new TemplateHydrationReadOverrideModel;
        $model->setRawAttributes(['id' => 1, 'title' => 'hello']);

        $this->assertSame('hello!', $model->title);
        $this->assertSame('hello!', $model->getAttribute('title'));
        $this->assertNull(Model::extractDirectAttributeValues([$model], 'title'));

        $plain = (new TemplateHydrationAccessorModel)->setRawAttributes(['id' => '3', 'title' => 'x', 'views' => '9']);
        $this->assertSame([9], Model::extractDirectAttributeValues([$plain], 'views'));
        $this->assertSame([3], Model::extractDirectAttributeValues([$plain]));
        $this->assertNull(Model::extractDirectAttributeValues([$plain], 'title'));
    }

    public function testClassMetadataIsCachedForMoreThanTwoHundredFiftySixClasses()
    {
        for ($i = 0; $i < 270; $i++) {
            $class = 'TemplateHydrationGenerated'.$i;

            if (! class_exists($class, false)) {
                eval('class '.$class.' extends \\'.TemplateHydrationCastsMethodModel::class.' {}');
            }

            $model = (new $class)->newQuery()->hydrate([['id' => '1', 'views' => '2'], ['id' => '2', 'views' => null]])[0];

            $this->assertSame(1, $model->id);
            $this->assertSame(2, $model->views);
            $this->assertSame(['id' => 1, 'views' => 2], $model->toArray());
        }

        $class = 'TemplateHydrationGenerated269';
        $this->assertTrue((new ReflectionProperty(Model::class, 'directReadKeys'))->getValue()[$class]['views']);
        $this->assertTrue((new ReflectionProperty(Model::class, 'templateHydratable'))->getValue()[$class]);
        $this->assertArrayHasKey($class, (new ReflectionProperty(Model::class, 'hydrationTemplates'))->getValue());
    }

    public function testSingleAttributeDirtyCheckMatchesTheDirtyList()
    {
        $model = new TemplateHydrationAccessorModel;
        $model->setRawAttributes(['id' => 1, 'title' => 'a', 'views' => '5', 'meta' => '{"a":1}'], true);
        $model->mergeCasts(['meta' => 'array']);

        $model->views = 5;
        $model->title = 'b';
        $model->meta = ['a' => 1];
        $model->extra = 'new';

        foreach (['id', 'title', 'views', 'meta', 'extra', 'missing', '', '0'] as $key) {
            $this->assertSame(array_key_exists($key, $model->getDirty()), $model->isDirty($key), $key);
            $this->assertSame(! $model->isDirty($key), $model->isClean($key), $key);
        }

        $this->assertTrue($model->isDirty(['views', 'title']));
        $this->assertFalse($model->isDirty(['views', 'meta']));
        $this->assertTrue($model->isDirty('views', 'title'));
        $this->assertTrue($model->isDirty());

        $custom = new TemplateHydrationDirtyOverrideModel;
        $custom->setRawAttributes(['id' => 1, 'title' => 'a'], true);
        $custom->title = 'b';
        $this->assertFalse($custom->isDirty('title'));
    }

    public function testCanonicalTimestampsAreComparedAsStringsOnlyInUtc()
    {
        Date::useDefault();
        $model = new TemplateHydrationAccessorModel;
        $model->setDateFormat('Y-m-d H:i:s');
        $model->setRawAttributes(['id' => 1, 'updated_at' => '2026-03-08 02:30:00'], true);

        date_default_timezone_set('UTC');
        $model->setRawAttributes(['id' => 1, 'updated_at' => '2026-03-08 03:30:00']);
        $this->assertTrue($model->isDirty('updated_at'));
        $this->assertSame(['updated_at' => '2026-03-08 03:30:00'], $model->getDirty());

        $model->setRawAttributes(['id' => 1, 'updated_at' => Carbon::parse('2026-03-08 02:30:00')]);
        $this->assertFalse($model->isDirty('updated_at'));

        // 02:30 does not exist on this day in New York and is read as 03:30.
        date_default_timezone_set('America/New_York');
        $model->setRawAttributes(['id' => 1, 'updated_at' => '2026-03-08 03:30:00']);
        $this->assertFalse($model->isDirty('updated_at'));
        $this->assertSame([], $model->getDirty());

        date_default_timezone_set('UTC');
        $custom = new TemplateHydrationAccessorModel;
        $custom->setDateFormat('Y-m-d');
        $custom->setRawAttributes(['id' => 1, 'updated_at' => '2026-03-08 02:30:00'], true);
        $custom->setRawAttributes(['id' => 1, 'updated_at' => '2026-03-08 03:30:00']);
        $this->assertFalse($custom->isDirty('updated_at'));
    }

    public function testUpdateRecordsChangesFromTheDirtyAttributes()
    {
        $connection = $this->useInMemoryConnection();
        $connection->statement('create table template_posts (id integer primary key, title text, views integer, meta text, deleted_at text, created_at text, updated_at text)');
        $connection->table('template_posts')->insert(['id' => 1, 'title' => 'first', 'views' => 5, 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00']);

        $dispatcher = new Dispatcher;
        Model::setEventDispatcher($dispatcher);
        $events = [];
        $dispatcher->listen('eloquent.updated: '.TemplateHydrationCastsMethodModel::class, function ($model) use (&$events) {
            $events[] = [array_keys($model->getChanges()), array_keys($model->getDirty()), $model->getPrevious()['views']];
        });

        $model = TemplateHydrationCastsMethodModel::query()->find(1);
        $model->views = 6;
        $model->title = 'first';

        $this->assertTrue($model->save());
        $this->assertSame(['views', 'updated_at'], array_keys($model->getChanges()));
        $this->assertSame(['views' => 5, 'updated_at' => '2026-01-01 00:00:00'], $model->getPrevious());
        $this->assertSame([[['views', 'updated_at'], ['views', 'updated_at'], 5]], $events);
        $this->assertFalse($model->isDirty());
        $this->assertTrue($model->wasChanged('views'));
        $this->assertFalse($model->wasChanged('title'));
        $this->assertSame(6, TemplateHydrationCastsMethodModel::query()->find(1)->views);

        $model->meta = ['a' => 1];
        $this->assertTrue($model->save());
        $this->assertSame(['meta' => '{"a":1}'], array_intersect_key($model->getChanges(), ['meta' => true]));
        $this->assertArrayNotHasKey('views', $model->getChanges());
    }

    public function testDateCastsAreSerializedLikeDateObjects()
    {
        Date::useDefault();
        Date::getFacadeRoot();
        date_default_timezone_set('UTC');

        $rows = [
            ['id' => 1, 'title' => 'a', 'day' => '2026-03-08', 'moment' => '2026-03-08 13:14:15', 'created_at' => '2026-03-08 23:59:59', 'updated_at' => '2026-03-09 01:02:03'],
            ['id' => 2, 'title' => 'b', 'day' => '2026-03-09 13:14:15', 'moment' => null, 'created_at' => '2026-03-10 00:00:00', 'updated_at' => '2026-03-10 00:00:00'],
        ];

        foreach ([new TemplateHydrationDateModel, new TemplateHydrationDateAccessorModel] as $model) {
            $model->setDateFormat('Y-m-d H:i:s');
            $models = array_map(fn ($row) => (clone $model)->setRawAttributes($row, true), $rows);

            $expected = array_map(fn ($hydrated) => array_merge($hydrated->getAttributes(), [
                'title' => $hydrated->title,
                'day' => $hydrated->day?->toJSON(),
                'moment' => $hydrated->moment?->toJSON(),
                'created_at' => $hydrated->created_at->toJSON(),
                'updated_at' => $hydrated->updated_at->toJSON(),
            ]), $models);

            $this->assertSame('2026-03-08T00:00:00.000000Z', $expected[0]['day']);
            $this->assertSame('2026-03-09T00:00:00.000000Z', $expected[1]['day']);
            $this->assertSame('2026-03-08T00:00:00.000000Z', $expected[0]['created_at']);
            $this->assertSame($expected, array_map(fn ($hydrated) => $hydrated->toArray(), $models), $model::class);
            $this->assertSame($expected, $model->newCollection($models)->toArray(), $model::class);
        }
    }

    public function testBelongsToEagerLoadMatchesParentsOnce()
    {
        $connection = $this->useInMemoryConnection();
        $connection->statement('create table template_posts (id integer primary key, title text, views integer, meta text, author_id integer, deleted_at text, created_at text, updated_at text)');
        $connection->statement('create table template_authors (id integer primary key, name text)');
        $connection->table('template_authors')->insert([['id' => 10, 'name' => 'ada'], ['id' => 11, 'name' => 'bob']]);
        $connection->table('template_posts')->insert([
            ['id' => 1, 'title' => 'a', 'author_id' => 10],
            ['id' => 2, 'title' => 'b', 'author_id' => null],
            ['id' => 3, 'title' => 'c', 'author_id' => 11],
            ['id' => 4, 'title' => 'd', 'author_id' => 10],
            ['id' => 5, 'title' => 'e', 'author_id' => 99],
        ]);

        $posts = TemplateHydrationPostWithAuthor::with('author')->orderBy('id')->get();

        $this->assertSame(['ada', null, 'bob', 'ada', null], $posts->map(fn ($post) => $post->author?->name)->all());
        $this->assertSame($posts[0]->author, $posts[3]->author);

        $loaded = TemplateHydrationPostWithAuthor::query()->orderBy('id')->get()->load('author');
        $this->assertSame(['ada', null, 'bob', 'ada', null], $loaded->map(fn ($post) => $post->author?->name)->all());
    }

    public function testJoinedLoadIsNotRepeatedOnceKeysAreNotNativeIntegers()
    {
        $connection = $this->useInMemoryConnection();
        $connection->getPdo()->setAttribute(PDO::ATTR_STRINGIFY_FETCHES, true);
        $connection->statement('create table template_posts (id integer primary key, title text, author_id integer)');
        $connection->statement('create table template_authors (id integer primary key, name text)');
        $connection->table('template_authors')->insert(['id' => 10, 'name' => 'ada']);
        $connection->table('template_posts')->insert([['id' => 1, 'title' => 'a', 'author_id' => 10], ['id' => 2, 'title' => 'b', 'author_id' => null]]);

        $this->useHydrationMode('scalar');
        $joinable = new ReflectionProperty(Builder::class, 'joinableRelationClasses');
        $key = TemplateHydrationJoinedPost::class.'.author';
        $joinable->setValue(null, array_diff_key($joinable->getValue(), [$key => true]));

        $connection->enableQueryLog();
        $load = fn () => TemplateHydrationJoinedPost::with('author')->orderBy('id')->get()
            ->map(fn ($post) => $post->author?->name)->all();

        $this->assertSame(['ada', null], $load());
        $this->assertCount(2, $connection->getQueryLog());
        $this->assertSame(TemplateHydrationJoinedAuthor::class, $joinable->getValue()[$key]);

        // The joined statement is tried once, rejected for its string keys, and then left alone.
        $connection->flushQueryLog();
        $this->assertSame(['ada', null], $load());
        $this->assertCount(3, $connection->getQueryLog());
        $this->assertFalse($joinable->getValue()[$key]);

        $connection->flushQueryLog();
        $this->assertSame(['ada', null], $load());
        $this->assertCount(2, $connection->getQueryLog());
    }

    public function testJoinedLoadFailuresFromTheConnectionAreNotSwallowed()
    {
        $this->useInMemoryConnection();
        $builder = (new TemplateHydrationJoinedPost)->newQuery();
        $surface = new ReflectionMethod(Builder::class, 'joinFailureMustSurface');
        $permanent = new ReflectionMethod(Builder::class, 'joinFailureIsPermanent');

        $exception = function (string $state, int $code, string $message) {
            $previous = new PDOException("SQLSTATE[$state]: $message");
            $previous->errorInfo = [$state, $code, $message];

            return new QueryException('default', 'select 1', [], $previous);
        };

        $deadlock = $exception('40001', 1213, 'Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction');
        $gone = $exception('HY000', 2006, 'MySQL server has gone away');
        $unknownColumn = $exception('42S22', 1054, "Unknown column 'x' in 'field list'");
        $sqliteSyntax = $exception('HY000', 1, 'General error: 1 near "x": syntax error');
        $busy = $exception('HY000', 3024, 'Query execution was interrupted, maximum statement execution time exceeded');

        $this->assertTrue($surface->invoke($builder, $deadlock));
        $this->assertTrue($surface->invoke($builder, $gone));
        $this->assertFalse($surface->invoke($builder, $unknownColumn));
        $this->assertFalse($surface->invoke($builder, $sqliteSyntax));
        $this->assertFalse($surface->invoke($builder, $busy));

        $this->assertTrue($permanent->invoke($builder, $unknownColumn));
        $this->assertTrue($permanent->invoke($builder, $sqliteSyntax));
        $this->assertFalse($permanent->invoke($builder, $busy));
    }
}

class TemplateHydrationCastsMethodModel extends Model
{
    public static $castCalls = 0;

    public static $stringViews = false;

    protected $table = 'template_posts';

    protected $guarded = [];

    protected function casts(): array
    {
        static::$castCalls++;

        return ['views' => static::$stringViews ? 'string' : 'integer', 'meta' => 'array'];
    }
}

abstract class TemplateHydrationBaseModel extends Model
{
    protected $guarded = [];
}

class TemplateHydrationAccessorModel extends TemplateHydrationBaseModel
{
    protected $table = 'template_posts';

    protected $casts = ['views' => 'integer'];

    protected $hidden = ['meta'];

    protected function title(): Attribute
    {
        return Attribute::get(fn ($value) => strtoupper((string) $value));
    }

    public function getFullNameAttribute($value)
    {
        return 'legacy:'.$value;
    }
}

class TemplateHydrationSoftDeletesModel extends TemplateHydrationBaseModel
{
    use SoftDeletes;

    protected $table = 'template_posts';
}

class TemplateHydrationUuidModel extends TemplateHydrationBaseModel
{
    use HasUuids;

    protected $table = 'template_posts';
}

class TemplateHydrationBootedModel extends TemplateHydrationBaseModel
{
    protected $table = 'template_posts';

    protected static function booted()
    {
        static::addGlobalScope('visible', fn ($query) => $query->whereNotNull('title'));
    }
}

class TemplateHydrationConstructorModel extends Model
{
    public function __construct(array $attributes = [])
    {
        parent::__construct($attributes);
    }
}

class TemplateHydrationCloneModel extends Model
{
    public function __clone()
    {
        //
    }
}

class TemplateHydrationNewFromBuilderModel extends Model
{
    public $marker;

    public function newFromBuilder($attributes = [], $connection = null)
    {
        $model = parent::newFromBuilder($attributes, $connection);
        $model->marker = 'built';

        return $model;
    }
}

trait TemplateHydrationInitializer
{
    public $initialized;

    public function initializeTemplateHydrationInitializer()
    {
        $this->initialized = new \stdClass;
    }
}

class TemplateHydrationInitializerModel extends Model
{
    use TemplateHydrationInitializer;
}

class TemplateHydrationFillModel extends Model
{
    public function fill(array $attributes)
    {
        return parent::fill($attributes);
    }
}

class TemplateHydrationRetrievedEvent
{
    public static $ids = [];

    public function __construct($model)
    {
        static::$ids[] = $model->id;
    }
}

class TemplateHydrationDispatchesEventsModel extends Model
{
    protected $dispatchesEvents = ['retrieved' => TemplateHydrationRetrievedEvent::class];
}

class TemplateHydrationUpperCast implements \Illuminate\Contracts\Database\Eloquent\CastsAttributes
{
    public function get($model, string $key, $value, array $attributes)
    {
        return strtoupper((string) $value);
    }

    public function set($model, string $key, $value, array $attributes)
    {
        return $value;
    }
}

class TemplateHydrationReadOverrideModel extends Model
{
    public function getAttributeValue($key)
    {
        $value = parent::getAttributeValue($key);

        return is_string($value) ? $value.'!' : $value;
    }
}

class TemplateHydrationDirtyOverrideModel extends Model
{
    public function getDirty()
    {
        return [];
    }
}

class TemplateHydrationDateModel extends Model
{
    protected $casts = ['day' => 'date', 'moment' => 'immutable_datetime', 'created_at' => 'immutable_date'];
}

class TemplateHydrationDateAccessorModel extends TemplateHydrationDateModel
{
    public function getTitleAttribute($value)
    {
        return 'title:'.$value;
    }
}

class TemplateHydrationPostWithAuthor extends Model
{
    protected $table = 'template_posts';

    public function author()
    {
        return $this->belongsTo(TemplateHydrationJoinedAuthor::class, 'author_id');
    }
}

class TemplateHydrationJoinedPost extends Model
{
    protected $table = 'template_posts';

    public $timestamps = false;

    public function author()
    {
        return $this->belongsTo(TemplateHydrationJoinedAuthor::class);
    }
}

class TemplateHydrationJoinedAuthor extends Model
{
    protected $table = 'template_authors';

    public $timestamps = false;
}
