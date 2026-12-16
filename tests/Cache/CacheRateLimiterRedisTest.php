<?php

namespace Illuminate\Tests\Cache;

use DateInterval;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\RateLimiter;
use Illuminate\Cache\RedisStore;
use Illuminate\Cache\Repository;
use Illuminate\Contracts\Redis\Factory;
use Illuminate\Redis\Connections\PhpRedisClusterConnection;
use Illuminate\Redis\Connections\PhpRedisConnection;
use Illuminate\Redis\Connections\PredisConnection;
use Illuminate\Support\Carbon;
use Mockery as m;
use PHPUnit\Framework\TestCase;
use Predis\Response\ServerException;

class CacheRateLimiterRedisTest extends TestCase
{
    protected function tearDown(): void
    {
        Carbon::setTestNow();
        m::close();

        parent::tearDown();
    }

    public function testHitUsesASingleScriptCallOnPhpRedis()
    {
        Carbon::setTestNow(Carbon::createFromTimestamp(1700000000));

        $connection = $this->phpRedisConnection();
        $connection->shouldReceive('command')->once()->with('evalsha', m::on(function ($parameters) {
            return $parameters[1] === ['prefix:key', 'prefix:key:timer', 1700000060, 60, 1] && $parameters[2] === 2;
        }))->andReturn([3, 0]);

        $limiter = new RateLimiter(new Repository($this->store($connection)));

        $this->assertSame(3, $limiter->hit('key', 60));
    }

    public function testHitLoadsTheScriptWhenRedisDoesNotKnowIt()
    {
        $client = m::mock();
        $client->shouldReceive('clearLastError')->once();

        $connection = $this->phpRedisConnection();
        $connection->shouldReceive('client')->andReturn($client);
        $connection->shouldReceive('command')->once()->with('evalsha', m::type('array'))->andReturn(false);
        $connection->shouldReceive('command')->once()->with('eval', m::on(function ($parameters) {
            return str_contains($parameters[0], 'incrby') && $parameters[1][0] === 'prefix:key';
        }))->andReturn([1, 1]);

        $limiter = new RateLimiter(new Repository($this->store($connection)));

        $this->assertSame(1, $limiter->hit('key', 60));
    }

    public function testHitLoadsTheScriptWhenRedisDoesNotKnowItOnPredis()
    {
        $connection = m::mock(PredisConnection::class);
        $connection->shouldReceive('command')->once()->with('evalsha', m::on(function ($parameters) {
            return $parameters[1] === 2 && $parameters[2] === 'prefix:key';
        }))->andThrow(new ServerException('NOSCRIPT No matching script.'));
        $connection->shouldReceive('command')->once()->with('eval', m::on(function ($parameters) {
            return $parameters[1] === 2 && $parameters[6] === 5;
        }))->andReturn([5, 1]);

        $limiter = new RateLimiter(new Repository($this->store($connection)));

        $this->assertSame(5, $limiter->increment('key', 60, 5));
    }

    public function testCounterWithoutExpirationIsRepairedLikeTheGenericPath()
    {
        $connection = $this->phpRedisConnection();
        $connection->shouldReceive('command')->once()->with('evalsha', m::type('array'))->andReturn([1, 0]);
        $connection->shouldReceive('withoutSerializationOrCompression')->once()->andReturnUsing(fn ($callback) => $callback());
        $connection->shouldReceive('setex')->once()->with('prefix:key', 60, 1)->andReturn(true);

        $limiter = new RateLimiter(new Repository($this->store($connection)));

        $this->assertSame(1, $limiter->hit('key', 60));
    }

    public function testClusterConnectionsUseTheGenericPath()
    {
        $connection = m::mock(PhpRedisClusterConnection::class);
        $connection->shouldReceive('serialized')->andReturn(false);
        $connection->shouldReceive('compressed')->andReturn(false);
        $connection->shouldReceive('withoutSerializationOrCompression')->andReturnUsing(fn ($callback) => $callback());
        $connection->shouldReceive('command')->twice()->with('eval', m::type('array'))->andReturn(1);
        $connection->shouldReceive('incrby')->once()->with('prefix:key', 1)->andReturn(1);

        $limiter = new RateLimiter(new Repository($this->store($connection)));

        $this->assertSame(1, $limiter->hit('key', 60));
    }

    public function testIntervalDecayUsesTheGenericPath()
    {
        $connection = $this->phpRedisConnection();
        $connection->shouldReceive('withoutSerializationOrCompression')->andReturnUsing(fn ($callback) => $callback());
        $connection->shouldReceive('command')->twice()->with('eval', m::type('array'))->andReturn(1);
        $connection->shouldReceive('incrby')->once()->with('prefix:key', 1)->andReturn(1);

        $limiter = new RateLimiter(new Repository($this->store($connection)));

        $this->assertSame(1, $limiter->hit('key', new DateInterval('PT30S')));
    }

    public function testRepositorySubclassesUseTheGenericPath()
    {
        $connection = $this->phpRedisConnection();
        $connection->shouldReceive('withoutSerializationOrCompression')->andReturnUsing(fn ($callback) => $callback());
        $connection->shouldReceive('command')->twice()->with('eval', m::type('array'))->andReturn(1);
        $connection->shouldReceive('incrby')->once()->andReturn(1);

        $limiter = new RateLimiter(new class($this->store($connection)) extends Repository {
            //
        });

        $this->assertSame(1, $limiter->hit('key', 60));
    }

    public function testTimerFollowsTheCarbonTestTime()
    {
        $cache = new Repository(new ArrayStore);
        $limiter = new RateLimiter($cache);

        Carbon::setTestNow(Carbon::createFromTimestamp(1600000000));
        $limiter->hit('frozen', 60);
        $this->assertSame(1600000060, $cache->get('frozen:timer'));
        $this->assertSame(60, $limiter->availableIn('frozen'));

        Carbon::setTestNow(Carbon::createFromTimestamp(1600000045));
        $this->assertSame(15, $limiter->availableIn('frozen'));

        Carbon::setTestNow();
        $before = time();
        $limiter->hit('live', 60);
        $this->assertGreaterThanOrEqual($before + 60, $cache->get('live:timer'));
        $this->assertLessThanOrEqual(time() + 60, $cache->get('live:timer'));
    }

    protected function phpRedisConnection()
    {
        $connection = m::mock(PhpRedisConnection::class);
        $connection->shouldReceive('serialized')->andReturn(false);
        $connection->shouldReceive('compressed')->andReturn(false);

        return $connection;
    }

    protected function store($connection)
    {
        $redis = m::mock(Factory::class);
        $redis->shouldReceive('connection')->andReturn($connection);

        return new RedisStore($redis, 'prefix:');
    }
}
