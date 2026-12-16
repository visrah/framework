<?php

namespace Illuminate\Tests\Routing;

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\RateLimiter;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Cache\RedisStore;
use Illuminate\Cache\Repository;
use Illuminate\Contracts\Redis\Factory;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Redis\Connections\PhpRedisConnection;
use Illuminate\Routing\Route;
use Mockery as m;
use PHPUnit\Framework\TestCase;

class RoutingThrottleRequestsTest extends TestCase
{
    public function testRemainingAttemptsHeadersCountEachHit()
    {
        $limiter = new RateLimiter(new Repository(new ArrayStore));
        $middleware = new ThrottleRequests($limiter);

        foreach ([2, 1, 0] as $remaining) {
            $response = $middleware->handle($this->request(), fn () => new Response('ok'), 3, 1);

            $this->assertSame('3', $response->headers->get('X-RateLimit-Limit'));
            $this->assertSame((string) $remaining, $response->headers->get('X-RateLimit-Remaining'));
        }

        try {
            $middleware->handle($this->request(), fn () => new Response('ok'), 3, 1);
            $this->fail('The fourth attempt should be throttled.');
        } catch (ThrottleRequestsException $e) {
            $this->assertSame('0', (string) $e->getHeaders()['X-RateLimit-Remaining']);
        }
    }

    public function testEachNamedLimitReportsItsOwnRemainingAttempts()
    {
        $limiter = new RateLimiter(new Repository(new ArrayStore));
        $limiter->for('shared', fn () => [Limit::perMinute(5)->by('same'), Limit::perHour(10)->by('same')]);
        $limiter->for('distinct', fn () => [Limit::perMinute(5)->by('one'), Limit::perHour(10)->by('two')]);
        $middleware = new ThrottleRequests($limiter);

        $response = $middleware->handle($this->request(), fn () => new Response('ok'), 'shared');

        // Named limiters give duplicate keys their own counters.
        $this->assertSame('5', $response->headers->get('X-RateLimit-Limit'));
        $this->assertSame('4', $response->headers->get('X-RateLimit-Remaining'));

        $response = $middleware->handle($this->request(), fn () => new Response('ok'), 'distinct');

        $this->assertSame('5', $response->headers->get('X-RateLimit-Limit'));
        $this->assertSame('4', $response->headers->get('X-RateLimit-Remaining'));
    }

    public function testAfterCallbackLimitsOnlyCountMatchingResponses()
    {
        $limiter = new RateLimiter(new Repository(new ArrayStore));
        $limiter->for('failures', fn () => Limit::perMinute(3)->by('failures')->after(fn ($response) => $response->getStatusCode() === 422));
        $middleware = new ThrottleRequests($limiter);

        $response = $middleware->handle($this->request(), fn () => new Response('ok'), 'failures');
        $this->assertSame('3', $response->headers->get('X-RateLimit-Remaining'));

        $response = $middleware->handle($this->request(), fn () => new Response('invalid', 422), 'failures');
        $this->assertSame('2', $response->headers->get('X-RateLimit-Remaining'));
    }

    public function testRedisBackedLimiterCountsEachHitWithOneScriptCall()
    {
        $data = [];
        $scriptCalls = 0;

        $connection = m::mock(PhpRedisConnection::class);
        $connection->shouldReceive('serialized')->andReturn(false);
        $connection->shouldReceive('compressed')->andReturn(false);
        $connection->shouldReceive('withoutSerializationOrCompression')->andReturnUsing(fn ($callback) => $callback());
        $connection->shouldReceive('get')->andReturnUsing(function ($key) use (&$data) {
            return $data[$key] ?? null;
        });
        $connection->shouldReceive('command')->with('evalsha', m::type('array'))->andReturnUsing(function ($method, $parameters) use (&$data, &$scriptCalls) {
            $scriptCalls++;
            [$key, $timer, $availableAt, , $amount] = $parameters[1];
            $data[$timer] ??= $availableAt;
            $added = ! isset($data[$key]);
            $data[$key] = ($data[$key] ?? 0) + $amount;

            return [$data[$key], (int) $added];
        });

        $redis = m::mock(Factory::class);
        $redis->shouldReceive('connection')->andReturn($connection);

        $middleware = new ThrottleRequests(new RateLimiter(new Repository(new RedisStore($redis, 'prefix:'))));

        foreach ([2, 1, 0] as $remaining) {
            $response = $middleware->handle($this->request(), fn () => new Response('ok'), 3, 1);

            $this->assertSame((string) $remaining, $response->headers->get('X-RateLimit-Remaining'));
        }

        try {
            $middleware->handle($this->request(), fn () => new Response('ok'), 3, 1);
            $this->fail('The fourth attempt should be throttled.');
        } catch (ThrottleRequestsException $e) {
            $this->assertSame('0', (string) $e->getHeaders()['X-RateLimit-Remaining']);
            $this->assertArrayHasKey('Retry-After', $e->getHeaders());
        }

        $this->assertSame(3, $scriptCalls);

        m::close();
    }

    protected function request(): Request
    {
        $request = Request::create('/');
        $route = new Route('GET', '/', fn () => 'ok');
        $request->setRouteResolver(fn () => $route);

        return $request;
    }
}
