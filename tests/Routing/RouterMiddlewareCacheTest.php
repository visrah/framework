<?php

namespace Illuminate\Tests\Routing;

use Illuminate\Container\Container;
use Illuminate\Events\Dispatcher;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use PHPUnit\Framework\TestCase;

class RouterMiddlewareCacheTest extends TestCase
{
    public function testEachRouteKeepsItsOwnResolvedMiddleware()
    {
        $router = $this->router();

        $first = $router->get('first', fn () => 'first')->middleware(['web', 'auth']);
        $second = $router->get('second', fn () => 'second')->middleware(['web', 'throttle:60,1', 'auth']);

        foreach ([1, 2, 3] as $pass) {
            $this->assertSame([
                CacheTestEncryptCookies::class, CacheTestStartSession::class, CacheTestAuthenticate::class,
            ], $router->gatherRouteMiddleware($first));

            $this->assertSame([
                CacheTestEncryptCookies::class, CacheTestStartSession::class,
                CacheTestAuthenticate::class, CacheTestThrottle::class.':60,1',
            ], $router->gatherRouteMiddleware($second));
        }
    }

    public function testResolvedMiddlewareFollowsRouterConfigurationChanges()
    {
        $router = $this->router();
        $route = $router->get('users', fn () => 'users')->middleware(['web', 'auth']);

        $this->assertSame([
            CacheTestEncryptCookies::class, CacheTestStartSession::class, CacheTestAuthenticate::class,
        ], $router->gatherRouteMiddleware($route));

        $router->aliasMiddleware('auth', CacheTestOther::class);
        $this->assertSame([
            CacheTestEncryptCookies::class, CacheTestStartSession::class, CacheTestOther::class,
        ], $router->gatherRouteMiddleware($route));

        $router->pushMiddlewareToGroup('web', CacheTestThrottle::class);
        $this->assertSame([
            CacheTestEncryptCookies::class, CacheTestStartSession::class, CacheTestThrottle::class, CacheTestOther::class,
        ], $router->gatherRouteMiddleware($route));

        $router->prependMiddlewareToGroup('web', CacheTestOther::class);
        $router->removeMiddlewareFromGroup('web', CacheTestEncryptCookies::class);
        $this->assertSame([
            CacheTestOther::class, CacheTestStartSession::class, CacheTestThrottle::class,
        ], $router->gatherRouteMiddleware($route));

        $router->middlewareGroup('web', [CacheTestStartSession::class]);
        $this->assertSame([
            CacheTestStartSession::class, CacheTestOther::class,
        ], $router->gatherRouteMiddleware($route));

        $router->middlewarePriority = [CacheTestOther::class, CacheTestStartSession::class];
        $this->assertSame([
            CacheTestOther::class, CacheTestStartSession::class,
        ], $router->gatherRouteMiddleware($route));
    }

    public function testResolvedMiddlewareFollowsRouteChanges()
    {
        $router = $this->router();
        $route = $router->get('users', fn () => 'users')->middleware(['web']);

        $this->assertSame([
            CacheTestEncryptCookies::class, CacheTestStartSession::class,
        ], $router->gatherRouteMiddleware($route));

        $route->withoutMiddleware(CacheTestStartSession::class);
        $this->assertSame([CacheTestEncryptCookies::class], $router->gatherRouteMiddleware($route));

        $route->middleware('auth');
        $route->computedMiddleware = null;
        $this->assertSame([
            CacheTestEncryptCookies::class, CacheTestAuthenticate::class,
        ], $router->gatherRouteMiddleware($route));

        $route->setAction(array_merge($route->getAction(), ['excluded_middleware' => []]));
        $this->assertSame([
            CacheTestEncryptCookies::class, CacheTestStartSession::class, CacheTestAuthenticate::class,
        ], $router->gatherRouteMiddleware($route));
    }

    public function testSubclassedRoutesAreResolvedEveryTime()
    {
        $router = $this->router();
        $route = new CacheTestRoute('GET', 'users', fn () => 'users');
        $route->middleware('auth');

        $this->assertSame([CacheTestAuthenticate::class], $router->gatherRouteMiddleware($route));

        $route->excluded = ['auth'];
        $this->assertSame([], $router->gatherRouteMiddleware($route));
    }

    protected function router(): Router
    {
        $container = new Container;
        $router = new Router(new Dispatcher($container), $container);

        $router->middlewareGroup('web', [CacheTestEncryptCookies::class, CacheTestStartSession::class]);
        $router->aliasMiddleware('auth', CacheTestAuthenticate::class);
        $router->aliasMiddleware('throttle', CacheTestThrottle::class);
        $router->middlewarePriority = [
            CacheTestEncryptCookies::class, CacheTestStartSession::class, CacheTestAuthenticate::class, CacheTestThrottle::class,
        ];

        return $router;
    }
}

class CacheTestEncryptCookies
{
}

class CacheTestStartSession
{
}

class CacheTestAuthenticate
{
}

class CacheTestThrottle
{
}

class CacheTestOther
{
}

class CacheTestRoute extends Route
{
    public array $excluded = [];

    public function excludedMiddleware()
    {
        return $this->excluded;
    }
}
