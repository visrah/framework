<?php

namespace Illuminate\Tests\Database;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Date;
use Illuminate\Tests\Database\Concerns\RestoresConnectionResolver;
use PHPUnit\Framework\TestCase;

class DatabaseEloquentDateReadTest extends TestCase
{
    use RestoresConnectionResolver;

    private $timezone;

    private $previousDispatcher;

    protected function setUp(): void
    {
        $this->timezone = date_default_timezone_get();
        $this->previousDispatcher = Model::getEventDispatcher();

        Model::unsetEventDispatcher();
        Date::useDefault();
        Carbon::setTestNow();

        $connection = $this->useInMemoryConnection();

        $connection->statement('create table date_read_posts (id integer primary key, title text, published_at datetime, deleted_at datetime, created_at datetime, updated_at datetime)');
        $connection->table('date_read_posts')->insert([
            ['id' => 1, 'title' => 'first', 'published_at' => '2024-03-10 02:30:00', 'deleted_at' => null, 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00'],
            ['id' => 2, 'title' => 'second', 'published_at' => null, 'deleted_at' => null, 'created_at' => '2026-01-02 03:04:05', 'updated_at' => null],
        ]);

        DateReadHydrateModel::$hydrated = 0;
        DateReadExtendingScope::$extended = 0;
        DateReadCustomBuilder::$hydrations = 0;
    }

    protected function tearDown(): void
    {
        date_default_timezone_set($this->timezone);
        Date::useDefault();
        Carbon::setTestNow();
        Model::flushHydrationTemplates();

        $this->previousDispatcher
            ? Model::setEventDispatcher($this->previousDispatcher)
            : Model::unsetEventDispatcher();
    }

    public function testTimestampAndDatetimeCastReadsMatchCarbonParsing(): void
    {
        foreach (['UTC', 'America/New_York'] as $zone) {
            date_default_timezone_set($zone);

            $post = DateReadPost::find(1);

            foreach (['created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00', 'published_at' => '2024-03-10 02:30:00'] as $key => $raw) {
                $expected = Carbon::createFromFormat('Y-m-d H:i:s', $raw);
                $date = $post->{$key};

                $this->assertSame(Carbon::class, $date::class);
                $this->assertEquals($expected, $date);
                $this->assertSame(serialize($expected), serialize($date));
                $this->assertSame($zone, $date->getTimezone()->getName());
                $this->assertSame($expected->toJSON(), json_encode($date) === false ? null : json_decode(json_encode($date)));
            }

            $this->assertNull(DateReadPost::find(2)->updated_at);
            $this->assertNull(DateReadPost::find(2)->published_at);
        }
    }

    public function testDateReadsReturnIndependentInstances(): void
    {
        $post = DateReadPost::find(1);

        $first = $post->created_at;
        $first->addYear()->setTimezone('Asia/Tokyo');

        $this->assertNotSame($first, $post->created_at);
        $this->assertSame('2026-01-01 00:00:00', $post->created_at->toDateTimeString());
        $this->assertSame('2026-01-01 00:00:00', $post->updated_at->toDateTimeString());
        $this->assertSame('2026-01-01 00:00:00', $post->getRawOriginal('created_at'));
    }

    public function testDateReadsHonorTestNowAndCustomDateHandlers(): void
    {
        $post = DateReadPost::find(1);

        Carbon::setTestNow('2020-05-05 05:05:05');
        $this->assertSame('2026-01-01 00:00:00', $post->created_at->toDateTimeString());
        Carbon::setTestNow();

        Date::use(CarbonImmutable::class);
        $this->assertInstanceOf(CarbonImmutable::class, $post->created_at);
        $this->assertInstanceOf(CarbonImmutable::class, $post->published_at);

        Date::use(fn ($date) => $date->addDay());
        $this->assertSame('2026-01-02 00:00:00', $post->created_at->toDateTimeString());

        Date::useDefault();
        $this->assertSame(Carbon::class, $post->created_at::class);
        $this->assertSame('2026-01-01 00:00:00', $post->created_at->toDateTimeString());
    }

    public function testDateReadsKeepOtherFormatsAndSettings(): void
    {
        $post = DateReadPost::find(1);

        $post->setRawAttributes(['created_at' => '2026-02-30 00:00:00', 'updated_at' => '2026-01-05', 'published_at' => 1700000000] + $post->getAttributes());

        $this->assertSame('2026-03-02 00:00:00', $post->created_at->toDateTimeString());
        $this->assertSame('2026-01-05 00:00:00', $post->updated_at->toDateTimeString());
        $this->assertSame(1700000000, $post->published_at->getTimestamp());

        $custom = (new DateReadPost)->setDateFormat('d/m/Y H:i');
        $custom->setRawAttributes(['created_at' => '05/01/2026 10:30']);
        $this->assertSame('2026-01-05 10:30:00', $custom->created_at->toDateTimeString());

        $raw = Model::withoutTimestamps(fn () => DateReadPost::find(1)->created_at);
        $this->assertSame('2026-01-01 00:00:00', $raw);

        $this->assertSame('2026-01-01 00:00:00', DateReadUntimedPost::find(1)->created_at);
        $this->assertSame('overridden', DateReadOverridingPost::find(1)->created_at);
        $this->assertSame('overridden', DateReadOverridingPost::find(1)->published_at);
    }

    public function testQueriesHydrateThroughCustomizedModels(): void
    {
        $this->assertSame([1, 2], DateReadPost::orderBy('id')->get()->modelKeys());
        $this->assertSame('first', DateReadPost::find(1)->title);
        $this->assertNull(DateReadPost::find(3));

        // A model's own hydrate() method is still what turns rows into models.
        $models = DateReadHydrateModel::orderBy('id')->get();
        $this->assertSame(1, DateReadHydrateModel::$hydrated);
        $this->assertSame(['FIRST', 'SECOND'], $models->pluck('title')->all());

        // A scope that extends the builder still sees the builder a hydration creates.
        $this->assertCount(2, DateReadExtendedScopeModel::get());
        $this->assertSame(2, DateReadExtendingScope::$extended);

        $this->assertCount(2, DateReadCustomBuilderModel::get());
        $this->assertSame(1, DateReadCustomBuilder::$hydrations);

        $this->assertCount(2, DateReadSoftDeletingPost::get());
        $this->assertSame('first', DateReadSoftDeletingPost::find(1)->title);
        $this->assertSame([1, 2], DateReadEagerPost::orderBy('id')->get()->modelKeys());
        $this->assertTrue(DateReadEagerPost::find(1)->relationLoaded('twin'));

        DateReadPost::resolveRelationUsing('hydrate', fn () => 'resolved');

        try {
            DateReadPost::find(1);
            $this->fail('The relation resolver named "hydrate" was not used.');
        } catch (\Throwable $e) {
            $this->assertStringContainsString('all()', $e->getMessage());
        }
    }
}

class DateReadPost extends Model
{
    protected $table = 'date_read_posts';

    protected function casts(): array
    {
        return ['published_at' => 'datetime'];
    }
}

class DateReadUntimedPost extends Model
{
    protected $table = 'date_read_posts';

    public $timestamps = false;
}

class DateReadOverridingPost extends DateReadPost
{
    protected function asDateTime($value)
    {
        return 'overridden';
    }
}

class DateReadHydrateModel extends Model
{
    protected $table = 'date_read_posts';

    public static $hydrated = 0;

    public function hydrate(array $items)
    {
        static::$hydrated++;

        return $this->newCollection(array_map(
            fn ($item) => $this->newFromBuilder(['title' => strtoupper(((array) $item)['title'])] + (array) $item),
            $items
        ));
    }
}

class DateReadExtendingScope implements Scope
{
    public static $extended = 0;

    public function apply(Builder $builder, Model $model)
    {
        //
    }

    public function extend(Builder $builder)
    {
        static::$extended++;
    }
}

class DateReadExtendedScopeModel extends Model
{
    protected $table = 'date_read_posts';

    protected static function booted()
    {
        static::addGlobalScope(new DateReadExtendingScope);
    }
}

class DateReadCollection extends Collection
{
    //
}

class DateReadCustomBuilder extends Builder
{
    public static $hydrations = 0;

    public function hydrate(array $items)
    {
        static::$hydrations++;

        return new DateReadCollection(parent::hydrate($items)->all());
    }
}

class DateReadCustomBuilderModel extends Model
{
    protected $table = 'date_read_posts';

    protected static string $builder = DateReadCustomBuilder::class;
}

class DateReadSoftDeletingPost extends Model
{
    use SoftDeletes;

    protected $table = 'date_read_posts';
}

class DateReadEagerPost extends Model
{
    protected $table = 'date_read_posts';

    protected $with = ['twin'];

    public function twin()
    {
        return $this->hasOne(DateReadPost::class, 'id');
    }
}
