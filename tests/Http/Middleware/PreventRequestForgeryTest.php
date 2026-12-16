<?php

namespace Illuminate\Tests\Http\Middleware;

use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Encryption\Encrypter;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Exceptions\OriginMismatchException;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Carbon;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\TestCase;

class PreventRequestForgeryTest extends TestCase
{
    use VerifiesDoubles;

    protected $session = [];

    protected function tearDown(): void
    {
        PreventRequestForgery::flushState();

        Container::setInstance(null);
    }

    public function test_same_origin_header_passes()
    {
        $middleware = $this->createMiddleware();
        $request = $this->createRequest(['HTTP_SEC_FETCH_SITE' => 'same-origin']);

        $response = $middleware->handle($request, fn (): Response => new Response('OK'));

        $this->assertSame('OK', $response->getContent());
    }

    public function test_same_site_header_rejected_by_default()
    {
        $middleware = $this->createMiddleware();
        $request = $this->createRequest(['HTTP_SEC_FETCH_SITE' => 'same-site']);

        $this->expectException(TokenMismatchException::class);

        $middleware->handle($request, fn (): Response => new Response('OK'));
    }

    public function test_same_site_header_passes_when_allowed()
    {
        PreventRequestForgery::allowSameSite();

        $middleware = $this->createMiddleware();
        $request = $this->createRequest(['HTTP_SEC_FETCH_SITE' => 'same-site']);

        $response = $middleware->handle($request, fn (): Response => new Response('OK'));

        $this->assertSame('OK', $response->getContent());
    }

    public function test_cross_site_with_valid_token_passes()
    {
        $middleware = $this->createMiddleware();
        $request = $this->createRequest(['HTTP_SEC_FETCH_SITE' => 'cross-site'], 'test-token');

        $response = $middleware->handle($request, fn (): Response => new Response('OK'));

        $this->assertSame('OK', $response->getContent());
    }

    public function test_cross_site_without_token_fails()
    {
        $middleware = $this->createMiddleware();
        $request = $this->createRequest(['HTTP_SEC_FETCH_SITE' => 'cross-site']);

        $this->expectException(TokenMismatchException::class);

        $middleware->handle($request, fn (): Response => new Response('OK'));
    }

    public function test_missing_header_without_token_fails()
    {
        $middleware = $this->createMiddleware();
        $request = $this->createRequest();

        $this->expectException(TokenMismatchException::class);

        $middleware->handle($request, fn (): Response => new Response('OK'));
    }

    public function test_origin_only_mode_rejects_cross_site()
    {
        PreventRequestForgery::useOriginOnly();

        $middleware = $this->createMiddleware();
        // Even with a valid token, origin-only mode rejects cross-site
        $request = $this->createRequest(['HTTP_SEC_FETCH_SITE' => 'cross-site'], 'test-token');

        $this->expectException(OriginMismatchException::class);

        $middleware->handle($request, fn (): Response => new Response('OK'));
    }

    public function test_origin_only_mode_rejects_missing_header()
    {
        PreventRequestForgery::useOriginOnly();

        $middleware = $this->createMiddleware();
        $request = $this->createRequest([], 'test-token');

        $this->expectException(OriginMismatchException::class);

        $middleware->handle($request, fn (): Response => new Response('OK'));
    }

    public function test_origin_only_mode_passes_same_origin()
    {
        PreventRequestForgery::useOriginOnly();

        $middleware = $this->createMiddleware();
        $request = $this->createRequest(['HTTP_SEC_FETCH_SITE' => 'same-origin']);

        $response = $middleware->handle($request, fn (): Response => new Response('OK'));

        $this->assertSame('OK', $response->getContent());
    }

    public function test_query_request_without_token_fails()
    {
        $middleware = $this->createMiddleware();
        $request = $this->createRequest(['HTTP_SEC_FETCH_SITE' => 'cross-site'], method: 'QUERY');

        $this->expectException(TokenMismatchException::class);

        $middleware->handle($request, fn (): Response => new Response('OK'));
    }

    public function test_query_request_with_valid_token_passes()
    {
        $middleware = $this->createMiddleware();
        $request = $this->createRequest(['HTTP_SEC_FETCH_SITE' => 'cross-site'], 'test-token', 'QUERY');

        $response = $middleware->handle($request, fn (): Response => new Response('OK'));

        $this->assertEquals('OK', $response->getContent());
    }

    protected function createRequest(array $server = [], ?string $token = null, string $method = 'POST')
    {
        $request = Request::create(
            'http://example.com/test',
            $method,
            $token ? ['_token' => $token] : [],
            [],
            [],
            $server
        );

        $session = new Store('test', new ArraySessionHandler(10));
        $session->put('_token', 'test-token');
        $request->setLaravelSession($session);

        return $request;
    }

    public function test_xsrf_cookie_expires_after_the_session_lifetime()
    {
        $this->withConfig(['lifetime' => 30]);

        // Other tests in the same process may leave a frozen "now" behind.
        Carbon::setTestNow();

        $before = time();
        $cookie = $this->xsrfCookie($this->createRequest([], 'test-token'));

        $this->assertSame('test-token', $cookie->getValue());
        $this->assertGreaterThanOrEqual($before + 1800, $cookie->getExpiresTime());
        $this->assertLessThanOrEqual(time() + 1800, $cookie->getExpiresTime());
    }

    public function test_xsrf_cookie_expiration_follows_the_mocked_clock()
    {
        $this->withConfig(['lifetime' => 30]);

        Carbon::setTestNow(Carbon::create(2001, 2, 3, 4, 5, 6, 'UTC'));

        try {
            $cookie = $this->xsrfCookie($this->createRequest([], 'test-token'));
        } finally {
            Carbon::setTestNow();
        }

        $this->assertSame(Carbon::create(2001, 2, 3, 4, 35, 6, 'UTC')->getTimestamp(), $cookie->getExpiresTime());
    }

    public function test_unchanged_xsrf_cookie_is_sent_again_by_default()
    {
        $this->withConfig(['lifetime' => 30]);

        $request = $this->createRequest([], 'test-token');
        $request->cookies->set('XSRF-TOKEN', 'test-token');

        $this->assertNotNull($this->xsrfCookie($request));
    }

    public function test_unchanged_xsrf_cookie_may_be_skipped_when_configured()
    {
        $this->withConfig(['lifetime' => 30, 'skip_unchanged_xsrf_cookie' => true]);

        $request = $this->createRequest([], 'test-token');
        $request->cookies->set('XSRF-TOKEN', 'test-token');
        $this->assertNull($this->xsrfCookie($request));

        $request = $this->createRequest([], 'test-token');
        $request->cookies->set('XSRF-TOKEN', 'stale-token');
        $this->assertSame('test-token', $this->xsrfCookie($request)->getValue());

        $this->assertSame('test-token', $this->xsrfCookie($this->createRequest([], 'test-token'))->getValue());
    }

    protected function xsrfCookie(Request $request)
    {
        $app = new Application;
        $app->instance('config', new Repository(['session' => $this->session + [
            'path' => '/', 'domain' => null, 'secure' => false, 'same_site' => 'lax',
        ]]));

        $middleware = new PreventRequestForgeryWithCookieTestStub($app, new Encrypter(str_repeat('a', 16)));

        $response = $middleware->handle($request, fn (): Response => new Response('OK'));

        foreach ($response->headers->getCookies() as $cookie) {
            if ($cookie->getName() === 'XSRF-TOKEN') {
                return $cookie;
            }
        }

        return null;
    }

    protected function withConfig(array $session): void
    {
        $this->session = $session;
    }

    protected function createMiddleware()
    {
        return new PreventRequestForgeryTestStub(
            new Application,
            new Encrypter(str_repeat('a', 16))
        );
    }
}

class PreventRequestForgeryTestStub extends PreventRequestForgery
{
    protected $addHttpCookie = false;

    protected function runningUnitTests()
    {
        return false;
    }
}

class PreventRequestForgeryWithCookieTestStub extends PreventRequestForgery
{
    protected function runningUnitTests()
    {
        return false;
    }
}
