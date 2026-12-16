<?php

namespace Illuminate\Tests\Http\Middleware;

use Fruitcake\Cors\CorsService;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Http\Middleware\HandleCors;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use PHPUnit\Framework\TestCase;

class HandleCorsTest extends TestCase
{
    protected function tearDown(): void
    {
        HandleCors::flushState();

        parent::tearDown();
    }

    public function testChangedConfigurationStartsFromAFreshService()
    {
        [$config, $middleware] = $this->middleware([
            'paths' => ['api/*'],
            'allowed_origins' => ['https://a.test'],
            'allowed_methods' => ['GET'],
            'supports_credentials' => true,
            'max_age' => 60,
        ]);

        $response = $this->preflight($middleware);
        $this->assertSame('https://a.test', $response->headers->get('Access-Control-Allow-Origin'));
        $this->assertSame('true', $response->headers->get('Access-Control-Allow-Credentials'));
        $this->assertSame('60', $response->headers->get('Access-Control-Max-Age'));

        $config->set('cors', ['paths' => ['api/*'], 'allowed_origins' => ['*']]);

        // Options missing from the new configuration fall back to the defaults, as with a new middleware...
        $response = $this->preflight($middleware);
        $expected = $this->preflight(new HandleCors(Container::getInstance(), new CorsService));
        $this->assertSame('*', $response->headers->get('Access-Control-Allow-Origin'));
        $this->assertFalse($response->headers->has('Access-Control-Allow-Credentials'));
        $this->assertSame($this->headers($expected), $this->headers($response));
    }

    public function testRepeatedRequestsMatchANewMiddlewarePerRequest()
    {
        $options = [
            'paths' => ['api/*'],
            'allowed_origins' => ['https://a.test', 'https://*.b.test'],
            'allowed_methods' => ['*'],
            'allowed_headers' => ['*'],
            'exposed_headers' => ['X-Total'],
            'supports_credentials' => true,
        ];

        [, $shared] = $this->middleware($options);

        $requests = [
            fn () => $this->request('/api/x', 'OPTIONS', ['HTTP_ORIGIN' => 'https://c.b.test', 'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'PUT']),
            fn () => $this->request('/api/x', 'GET', ['HTTP_ORIGIN' => 'https://a.test']),
            fn () => $this->request('/api/x', 'GET', ['HTTP_ORIGIN' => 'https://evil.test']),
            fn () => $this->request('/api/x', 'GET'),
            fn () => $this->request('/api/x', 'OPTIONS'),
            fn () => $this->request('/web', 'GET', ['HTTP_ORIGIN' => 'https://a.test']),
        ];

        for ($i = 0; $i < 3; $i++) {
            foreach ($requests as $request) {
                $fresh = new HandleCors(Container::getInstance(), new CorsService);

                $this->assertSame(
                    $this->headers($fresh->handle($request(), fn () => new Response('ok'))),
                    $this->headers($shared->handle($request(), fn () => new Response('ok')))
                );
            }
        }
    }

    public function testPathMatching()
    {
        $cases = [
            [['api/*'], '/api/users', true],
            [['api/*'], '/web', false],
            [['/'], '/', true],
            [['http://localhost/api/*'], '/api/users?x=1', true],
            [['https://localhost/api/*'], '/api/users', false],
            [['Http://localhost/api/*'], '/api/users', false],
            [['*localhost/api*'], '/api/users', true],
            [['h*/web'], '/web', true],
            [['localhost' => ['web'], 'api/*'], '/web', true],
            [['localhost' => ['web'], 'api/*'], '/api/users', false],
            [['other.test' => ['web'], 'api/*'], '/api/users', true],
            [[], '/api/users', false],
        ];

        foreach ($cases as [$paths, $uri, $expected]) {
            [, $middleware] = $this->middleware(['paths' => $paths, 'allowed_origins' => ['*']]);

            $response = $middleware->handle($this->request($uri, 'GET'), fn () => new Response('ok'));

            $this->assertSame($expected, $response->headers->has('Access-Control-Allow-Origin'), json_encode([$paths, $uri]));
        }
    }

    protected function middleware(array $options): array
    {
        $container = new Container;
        $container->instance('config', $config = new Repository(['cors' => $options]));
        Container::setInstance($container);

        return [$config, new HandleCors($container, new CorsService)];
    }

    protected function preflight(HandleCors $middleware)
    {
        $request = $this->request('/api/x', 'OPTIONS', ['HTTP_ORIGIN' => 'https://a.test', 'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'GET']);

        return $middleware->handle($request, fn () => new Response('ok'));
    }

    protected function request(string $uri, string $method, array $server = []): Request
    {
        return Request::create('http://localhost'.$uri, $method, [], [], [], $server);
    }

    protected function headers($response): array
    {
        $headers = $response->headers->allPreserveCaseWithoutCookies();

        unset($headers['Date']);

        return [$response->getStatusCode(), $headers];
    }
}
