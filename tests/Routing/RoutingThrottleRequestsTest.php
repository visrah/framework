<?php

namespace Illuminate\Tests\Routing;

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\RateLimiter;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Cache\Repository;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Route;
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

    protected function request(): Request
    {
        $request = Request::create('/');
        $route = new Route('GET', '/', fn () => 'ok');
        $request->setRouteResolver(fn () => $route);

        return $request;
    }
}
