<?php

namespace Illuminate\Tests\Foundation\Http;

use Closure;
use Illuminate\Events\Dispatcher;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Events\Terminating;
use Illuminate\Foundation\Http\Kernel;
use Illuminate\Foundation\Http\Middleware\InvokeDeferredCallbacks;
use Illuminate\Foundation\Http\Middleware\TrimStrings;
use Illuminate\Http\Middleware\ValidatePostSize;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Router;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

class KernelTest extends TestCase
{
    public function testGetMiddlewareGroups()
    {
        $kernel = new Kernel($this->getApplication(), $this->getRouter());

        $this->assertSame([], $kernel->getMiddlewareGroups());
    }

    public function testGetRouteMiddleware()
    {
        $kernel = new Kernel($this->getApplication(), $this->getRouter());

        $this->assertSame([], $kernel->getRouteMiddleware());
    }

    public function testGetMiddlewarePriority()
    {
        $kernel = new Kernel($this->getApplication(), $this->getRouter());

        $this->assertEquals([
            \Illuminate\Foundation\Http\Middleware\HandlePrecognitiveRequests::class,
            \Illuminate\Cookie\Middleware\EncryptCookies::class,
            \Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse::class,
            \Illuminate\Session\Middleware\StartSession::class,
            \Illuminate\View\Middleware\ShareErrorsFromSession::class,
            \Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests::class,
            \Illuminate\Routing\Middleware\ThrottleRequests::class,
            \Illuminate\Routing\Middleware\ThrottleRequestsWithRedis::class,
            \Illuminate\Contracts\Session\Middleware\AuthenticatesSessions::class,
            \Illuminate\Routing\Middleware\SubstituteBindings::class,
            \Illuminate\Auth\Middleware\Authorize::class,
        ], $kernel->getMiddlewarePriority());
    }

    public function testAddToMiddlewarePriorityAfter()
    {
        $kernel = new Kernel($this->getApplication(), $this->getRouter());

        $kernel->addToMiddlewarePriorityAfter(
            [
                \Illuminate\Cookie\Middleware\EncryptCookies::class,
                \Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests::class,
            ],
            \Illuminate\Routing\Middleware\ValidateSignature::class,
        );

        $this->assertEquals([
            \Illuminate\Foundation\Http\Middleware\HandlePrecognitiveRequests::class,
            \Illuminate\Cookie\Middleware\EncryptCookies::class,
            \Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse::class,
            \Illuminate\Session\Middleware\StartSession::class,
            \Illuminate\View\Middleware\ShareErrorsFromSession::class,
            \Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests::class,
            \Illuminate\Routing\Middleware\ValidateSignature::class,
            \Illuminate\Routing\Middleware\ThrottleRequests::class,
            \Illuminate\Routing\Middleware\ThrottleRequestsWithRedis::class,
            \Illuminate\Contracts\Session\Middleware\AuthenticatesSessions::class,
            \Illuminate\Routing\Middleware\SubstituteBindings::class,
            \Illuminate\Auth\Middleware\Authorize::class,
        ], $kernel->getMiddlewarePriority());
    }

    public function testAddToMiddlewarePriorityAfterFirstMiddleware()
    {
        $kernel = new Kernel($this->getApplication(), $this->getRouter());

        $kernel->addToMiddlewarePriorityAfter(
            \Illuminate\Foundation\Http\Middleware\HandlePrecognitiveRequests::class,
            \Illuminate\Routing\Middleware\ValidateSignature::class,
        );

        $this->assertEquals([
            \Illuminate\Foundation\Http\Middleware\HandlePrecognitiveRequests::class,
            \Illuminate\Routing\Middleware\ValidateSignature::class,
            \Illuminate\Cookie\Middleware\EncryptCookies::class,
            \Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse::class,
            \Illuminate\Session\Middleware\StartSession::class,
            \Illuminate\View\Middleware\ShareErrorsFromSession::class,
            \Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests::class,
            \Illuminate\Routing\Middleware\ThrottleRequests::class,
            \Illuminate\Routing\Middleware\ThrottleRequestsWithRedis::class,
            \Illuminate\Contracts\Session\Middleware\AuthenticatesSessions::class,
            \Illuminate\Routing\Middleware\SubstituteBindings::class,
            \Illuminate\Auth\Middleware\Authorize::class,
        ], $kernel->getMiddlewarePriority());
    }

    public function testAddToMiddlewarePriorityAfterAdjacentMiddleware()
    {
        $kernel = new Kernel($this->getApplication(), $this->getRouter());

        $kernel->addToMiddlewarePriorityAfter(
            [
                \Illuminate\Cookie\Middleware\EncryptCookies::class,
                \Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse::class,
            ],
            \Illuminate\Routing\Middleware\ValidateSignature::class,
        );

        $this->assertEquals([
            \Illuminate\Foundation\Http\Middleware\HandlePrecognitiveRequests::class,
            \Illuminate\Cookie\Middleware\EncryptCookies::class,
            \Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse::class,
            \Illuminate\Routing\Middleware\ValidateSignature::class,
            \Illuminate\Session\Middleware\StartSession::class,
            \Illuminate\View\Middleware\ShareErrorsFromSession::class,
            \Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests::class,
            \Illuminate\Routing\Middleware\ThrottleRequests::class,
            \Illuminate\Routing\Middleware\ThrottleRequestsWithRedis::class,
            \Illuminate\Contracts\Session\Middleware\AuthenticatesSessions::class,
            \Illuminate\Routing\Middleware\SubstituteBindings::class,
            \Illuminate\Auth\Middleware\Authorize::class,
        ], $kernel->getMiddlewarePriority());
    }

    public function testAddToMiddlewarePriorityBefore()
    {
        $kernel = new Kernel($this->getApplication(), $this->getRouter());

        $kernel->addToMiddlewarePriorityBefore(
            [
                \Illuminate\Cookie\Middleware\EncryptCookies::class,
                \Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests::class,
            ],
            \Illuminate\Routing\Middleware\ValidateSignature::class,
        );

        $this->assertEquals([
            \Illuminate\Foundation\Http\Middleware\HandlePrecognitiveRequests::class,
            \Illuminate\Routing\Middleware\ValidateSignature::class,
            \Illuminate\Cookie\Middleware\EncryptCookies::class,
            \Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse::class,
            \Illuminate\Session\Middleware\StartSession::class,
            \Illuminate\View\Middleware\ShareErrorsFromSession::class,
            \Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests::class,
            \Illuminate\Routing\Middleware\ThrottleRequests::class,
            \Illuminate\Routing\Middleware\ThrottleRequestsWithRedis::class,
            \Illuminate\Contracts\Session\Middleware\AuthenticatesSessions::class,
            \Illuminate\Routing\Middleware\SubstituteBindings::class,
            \Illuminate\Auth\Middleware\Authorize::class,
        ], $kernel->getMiddlewarePriority());
    }

    public function testItTriggersTerminatingEvent()
    {
        $called = [];
        $app = $this->getApplication();
        $events = new Dispatcher($app);
        $app->instance('events', $events);
        $kernel = new Kernel($app, $this->getRouter());
        $app->instance('terminating-middleware', new class($called)
        {
            public function __construct(private &$called)
            {
                //
            }

            public function handle($request, $next)
            {
                return $next($request);
            }

            public function terminate($request, $response)
            {
                $this->called[] = 'terminating middleware';
            }
        });
        $kernel->setGlobalMiddleware([
            'terminating-middleware',
        ]);
        $events->listen(function (Terminating $terminating) use (&$called): void {
            $called[] = 'terminating event';
        });
        $app->terminating(function () use (&$called): void {
            $called[] = 'terminating callback';
        });

        $kernel->terminate(new Request(), new Response());

        $this->assertSame([
            'terminating event',
            'terminating middleware',
            'terminating callback',
        ], $called);
    }

    public function testStockGlobalMiddlewareIsSharedFromTheSecondRequest()
    {
        [$app, $kernel] = $this->getHandlingKernel([TrimStrings::class, ValidatePostSize::class, KernelTestTrimStrings::class]);

        $this->assertSame('{"a":"b"}', $this->handle($kernel)->getContent());
        $this->assertNull($this->globalMiddlewarePlan($kernel)['pipes']);

        $this->assertSame('{"a":"b"}', $this->handle($kernel)->getContent());
        $pipes = $this->globalMiddlewarePlan($kernel)['pipes'];
        $this->assertInstanceOf(TrimStrings::class, $pipes[0]);
        $this->assertInstanceOf(ValidatePostSize::class, $pipes[1]);
        $this->assertSame(KernelTestTrimStrings::class, $pipes[2]);

        $this->assertSame('{"a":"b"}', $this->handle($kernel)->getContent());
        $this->assertSame($pipes[0], $this->globalMiddlewarePlan($kernel)['pipes'][0]);
    }

    public function testSharedGlobalMiddlewareFollowsContainerBindings()
    {
        [$app, $kernel] = $this->getHandlingKernel([TrimStrings::class]);

        $this->handle($kernel);
        $this->handle($kernel);

        $app->instance(TrimStrings::class, new class
        {
            public function handle($request, $next)
            {
                return $next($request)->header('X-Swapped', 'yes');
            }
        });

        $response = $this->handle($kernel);
        $this->assertSame('yes', $response->headers->get('X-Swapped'));
        $this->assertSame('{"a":" b "}', $response->getContent());

        $app->forgetInstance(TrimStrings::class);

        $this->assertSame('{"a":"b"}', $this->handle($kernel)->getContent());
        $this->assertSame('{"a":"b"}', $this->handle($kernel)->getContent());
    }

    public function testGlobalMiddlewareIsResolvedFromAReplacedApplication()
    {
        [$app, $kernel] = $this->getHandlingKernel([TrimStrings::class]);

        $this->handle($kernel);
        $this->handle($kernel);

        [$other] = $this->getHandlingKernel([]);
        $other->instance(TrimStrings::class, new class
        {
            public function handle($request, $next)
            {
                return $next($request)->header('X-Other', 'yes');
            }
        });
        $kernel->setApplication($other);

        $this->assertSame('yes', $this->handle($kernel)->headers->get('X-Other'));
        $this->assertSame('yes', $this->handle($kernel)->headers->get('X-Other'));

        $kernel->setApplication($app);

        $this->assertNull($this->handle($kernel)->headers->get('X-Other'));
        $this->assertSame('{"a":"b"}', $this->handle($kernel)->getContent());
    }

    public function testResolvingCallbacksRegisteredLaterStillRunForEachRequest()
    {
        [$app, $kernel] = $this->getHandlingKernel([ValidatePostSize::class]);

        $this->handle($kernel, true);
        $this->handle($kernel, true);

        $resolved = 0;
        $app->resolving(ValidatePostSize::class, function () use (&$resolved) {
            $resolved++;
        });

        $this->handle($kernel, true);
        $this->handle($kernel, true);

        // Each request resolves the middleware for the pipeline and again to look for a terminate method...
        $this->assertSame(4, $resolved);
    }

    public function testSharedGlobalMiddlewareIsTerminated()
    {
        [$app, $kernel] = $this->getHandlingKernel([InvokeDeferredCallbacks::class, TrimStrings::class]);

        $app->instance(\Illuminate\Support\Defer\DeferredCallbackCollection::class, $deferred = new \Illuminate\Support\Defer\DeferredCallbackCollection);
        \Illuminate\Container\Container::setInstance($app);

        $calls = 0;

        for ($i = 0; $i < 3; $i++) {
            $deferred[] = new \Illuminate\Support\Defer\DeferredCallback(function () use (&$calls) {
                $calls++;
            });

            $this->handle($kernel, true);
        }

        $this->assertSame(3, $calls);
        $this->assertIsObject($this->globalMiddlewarePlan($kernel)['pipes'][0]);
    }

    public function testKernelWithCustomMiddlewareParsingTerminatesMiddleware()
    {
        $app = $this->getApplication();
        $app->instance('events', new Dispatcher($app));
        $kernel = new class($app, $this->getRouter()) extends Kernel
        {
            protected function parseMiddleware($middleware)
            {
                return [str_replace('alias-', '', $middleware), []];
            }
        };

        $terminated = [];
        $app->instance('terminating', new class($terminated)
        {
            public function __construct(private &$terminated)
            {
                //
            }

            public function terminate($request, $response)
            {
                $this->terminated[] = true;
            }
        });
        $kernel->setGlobalMiddleware(['alias-terminating']);

        $kernel->terminate(new Request, new Response);
        $kernel->terminate(new Request, new Response);

        $this->assertCount(2, $terminated);
    }

    public function testRequestStartedAtIsAvailableDuringTheRequest()
    {
        [$app, $kernel] = $this->getHandlingKernel([]);

        $before = microtime(true);
        $request = Request::create('/', 'GET');
        $kernel->handle($request);
        $startedAt = $kernel->requestStartedAt();

        $this->assertInstanceOf(Carbon::class, $startedAt);
        $this->assertSame(date_default_timezone_get(), $startedAt->getTimezone()->getName());
        $this->assertEqualsWithDelta($before, (float) $startedAt->format('U.u'), 1.0);
        $this->assertSame($startedAt, $kernel->requestStartedAt());

        $kernel->terminate($request, new Response);
        $this->assertNull($kernel->requestStartedAt());

        Carbon::setTestNow($now = Carbon::create(2020, 1, 2, 3, 4, 5));

        try {
            $kernel->handle($request = Request::create('/', 'GET'));
            $this->assertTrue($now->equalTo($kernel->requestStartedAt()));
            $kernel->terminate($request, new Response);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function testRequestLifecycleHandlersReceiveTheStartTime()
    {
        [$app, $kernel] = $this->getHandlingKernel([]);

        $startedAt = null;
        $kernel->whenRequestLifecycleIsLongerThan(-1, function ($started) use (&$startedAt) {
            $startedAt = $started;
        });

        $kernel->handle($request = Request::create('/', 'GET'));
        $kernel->terminate($request, new Response);

        $this->assertInstanceOf(Carbon::class, $startedAt);
        $this->assertSame('UTC', $startedAt->getTimezone()->getName());
    }

    /**
     * @return array{\Illuminate\Foundation\Application, \Illuminate\Foundation\Http\Kernel}
     */
    protected function getHandlingKernel(array $middleware)
    {
        $app = $this->getApplication();
        $app->instance('events', $events = new Dispatcher($app));
        $app->instance('config', new \Illuminate\Config\Repository(['app' => ['timezone' => 'UTC']]));
        $app->bootstrapWith([]);

        $router = new Router($events, $app);
        $router->any('/', fn (Request $request) => new Response(json_encode($request->all())));

        $kernel = new Kernel($app, $router);
        $kernel->setGlobalMiddleware($middleware);

        return [$app, $kernel];
    }

    protected function handle(Kernel $kernel, bool $terminate = false)
    {
        $request = Request::create('/', 'POST', ['a' => ' b ']);

        $response = $kernel->handle($request);

        if ($terminate) {
            $kernel->terminate($request, $response);
        }

        return $response;
    }

    protected function globalMiddlewarePlan(Kernel $kernel): ?array
    {
        return (new ReflectionProperty(Kernel::class, 'globalMiddlewarePlan'))->getValue($kernel);
    }

    /**
     * @return \Illuminate\Contracts\Foundation\Application
     */
    protected function getApplication()
    {
        return new Application;
    }

    /**
     * @return \Illuminate\Routing\Router
     */
    protected function getRouter()
    {
        return new Router(new Dispatcher);
    }
}

class KernelTestTrimStrings extends TrimStrings
{
    //
}
