<?php

namespace Illuminate\Foundation\Http;

use Carbon\CarbonInterval;
use Closure;
use DateTimeInterface;
use Illuminate\Container\Container;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Http\Kernel as KernelContract;
use Illuminate\Foundation\Events\Terminating;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Routing\Pipeline;
use Illuminate\Routing\Router;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Request;
use Illuminate\Support\InteractsWithTime;
use InvalidArgumentException;
use ReflectionClass;
use ReflectionMethod;
use Throwable;

use function class_exists;
use function count;
use function date_default_timezone_get;
use function dirname;
use function in_array;
use function is_a;
use function is_null;
use function is_string;
use function method_exists;
use function microtime;
use function property_exists;
use function realpath;
use function str_starts_with;
use function strpos;
use function substr;

class Kernel implements KernelContract
{
    use InteractsWithTime;

    /**
     * The application implementation.
     *
     * @var \Illuminate\Contracts\Foundation\Application
     */
    protected $app;

    /**
     * The router instance.
     *
     * @var \Illuminate\Routing\Router
     */
    protected $router;

    /**
     * The bootstrap classes for the application.
     *
     * @var string[]
     */
    protected $bootstrappers = [
        \Illuminate\Foundation\Bootstrap\LoadEnvironmentVariables::class,
        \Illuminate\Foundation\Bootstrap\LoadConfiguration::class,
        \Illuminate\Foundation\Bootstrap\HandleExceptions::class,
        \Illuminate\Foundation\Bootstrap\RegisterFacades::class,
        \Illuminate\Foundation\Bootstrap\RegisterProviders::class,
        \Illuminate\Foundation\Bootstrap\BootProviders::class,
    ];

    /**
     * The application's middleware stack.
     *
     * @var array<int, class-string|string>
     */
    protected $middleware = [];

    /**
     * The application's route middleware groups.
     *
     * @var array<string, array<int, class-string|string>>
     */
    protected $middlewareGroups = [];

    /**
     * The application's route middleware.
     *
     * @var array<string, class-string|string>
     *
     * @deprecated
     */
    protected $routeMiddleware = [];

    /**
     * The application's middleware aliases.
     *
     * @var array<string, class-string|string>
     */
    protected $middlewareAliases = [];

    /**
     * All of the registered request duration handlers.
     *
     * @var array
     */
    protected $requestLifecycleDurationHandlers = [];

    /**
     * When the kernel starting handling the current request.
     *
     * @var \Illuminate\Support\Carbon|null
     */
    protected $requestStartedAt;

    /**
     * The wall clock time the current request started, kept until a Carbon instance is needed.
     *
     * @var array{float, string}|null
     */
    private $requestStartedAtTime;

    /**
     * Stock global middleware that keeps no per-request state, mapped to the
     * classes its constructor builds. A worker that serves many requests may
     * share one instance of these across requests while nothing could make
     * the container resolve them differently.
     *
     * @var array<class-string, list<class-string>>
     */
    private const SHAREABLE_GLOBAL_MIDDLEWARE = [
        \Illuminate\Http\Middleware\ValidatePathEncoding::class => [],
        \Illuminate\Foundation\Http\Middleware\InvokeDeferredCallbacks::class => [],
        \Illuminate\Http\Middleware\TrustProxies::class => [],
        \Illuminate\Http\Middleware\HandleCors::class => [\Fruitcake\Cors\CorsService::class],
        \Illuminate\Foundation\Http\Middleware\PreventRequestsDuringMaintenance::class => [],
        \Illuminate\Http\Middleware\ValidatePostSize::class => [],
        \Illuminate\Foundation\Http\Middleware\TrimStrings::class => [],
        \Illuminate\Foundation\Http\Middleware\ConvertEmptyStringsToNull::class => [],
    ];

    /**
     * The global middleware resolved for the current application, once a
     * second request shows the kernel is serving a long-lived worker.
     *
     * @var array{app: \Illuminate\Contracts\Foundation\Application, middleware: array, revision: int|null, pipes: array|null, terminators: array, checked: list<string>}|null
     */
    private $globalMiddlewarePlan;

    /**
     * Middleware known to have no termination hook, with the container instances the answer relies on.
     *
     * @var array<string, array<string, object>>
     */
    private $terminationSkips = [];

    /**
     * The container resolution revision the termination skips were recorded at.
     *
     * @var int|null
     */
    private $terminationSkipsRevision;

    /**
     * The application the termination skips were recorded for.
     *
     * @var \Illuminate\Contracts\Foundation\Application|null
     */
    private $terminationSkipsApp;

    /**
     * Whether each kernel class keeps the stock parseMiddleware method.
     *
     * @var array<class-string, bool>
     */
    private static $stockMiddlewareParsers = [];

    /**
     * Closures that read container state needed to validate the caches above.
     *
     * @var array{\Closure, \Closure, \Closure}|null
     */
    private static $containerProbes;

    /**
     * The constructor dependencies the container relies on when it skips constructing stock middleware, once read.
     *
     * @var array<class-string, list<class-string>>|null
     */
    private static $stockMiddlewareDependencies;

    /**
     * The priority-sorted list of middleware.
     *
     * Forces non-global middleware to always be in the given order.
     *
     * @var string[]
     */
    protected $middlewarePriority = [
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
    ];

    /**
     * Create a new HTTP kernel instance.
     */
    public function __construct(Application $app, Router $router)
    {
        $this->app = $app;
        $this->router = $router;

        $this->syncMiddlewareToRouter();
    }

    /**
     * Handle an incoming HTTP request.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    public function handle($request)
    {
        // Without lifecycle handlers or a mocked clock the start time is only
        // read on demand, so the Carbon instance is built when it is asked for.
        if ($this->requestLifecycleDurationHandlers === [] &&
            self::keepsStockMethods(static::class) && ! Carbon::hasTestNow()) {
            $this->requestStartedAt = null;
            $this->requestStartedAtTime = [microtime(true), date_default_timezone_get()];
        } else {
            $this->requestStartedAt = Carbon::now();
            $this->requestStartedAtTime = null;
        }

        try {
            $request->enableHttpMethodParameterOverride();

            $response = $this->sendRequestThroughRouter($request);
        } catch (Throwable $e) {
            $this->reportException($e);

            $response = $this->renderException($request, $e);
        }

        $this->app['events']->dispatch(
            new RequestHandled($request, $response)
        );

        return $response;
    }

    /**
     * Send the given request through the middleware / router.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    protected function sendRequestThroughRouter($request)
    {
        $this->app->instance('request', $request);

        Request::clearResolvedInstance();

        $this->bootstrap();

        return (new Pipeline($this->app))
            ->send($request)
            ->through($this->app->shouldSkipMiddleware() ? [] : $this->globalMiddlewarePipes())
            ->then($this->dispatchToRouter());
    }

    /**
     * Get the global middleware pipes, sharing stock stateless middleware instances across requests.
     *
     * The first request served by an application uses the middleware names as
     * given, so a kernel that handles a single request does no extra work.
     *
     * @return array
     */
    private function globalMiddlewarePipes()
    {
        $plan = $this->globalMiddlewarePlan;

        if ($plan === null || $plan['app'] !== $this->app || $plan['middleware'] !== $this->middleware) {
            $this->globalMiddlewarePlan = [
                'app' => $this->app, 'middleware' => $this->middleware, 'revision' => null,
                'pipes' => null, 'terminators' => [], 'checked' => [],
            ];

            return $this->middleware;
        }

        if ($plan['pipes'] !== null && $this->globalMiddlewarePlanIsCurrent($plan)) {
            return $plan['pipes'];
        }

        return $this->buildGlobalMiddlewarePlan();
    }

    /**
     * Resolve the shareable global middleware and record what the instances rely on.
     *
     * @return array
     */
    private function buildGlobalMiddlewarePlan()
    {
        $probes = self::containerProbes($this->app);

        $pipes = $this->middleware;
        $terminators = [];
        $checked = [];

        if ($probes !== null) {
            $revision = $probes[0]($this->app);

            foreach ($this->middleware as $key => $middleware) {
                if (! is_string($middleware) ||
                    ! isset(self::SHAREABLE_GLOBAL_MIDDLEWARE[$middleware]) ||
                    ! self::isFrameworkClass($middleware)) {
                    continue;
                }

                $names = [$middleware, ...self::SHAREABLE_GLOBAL_MIDDLEWARE[$middleware]];

                if (! $probes[1]($this->app, $names) || $probes[2]($this->app, $names)) {
                    continue;
                }

                try {
                    $instance = $this->app->make($middleware);
                } catch (Throwable) {
                    // Leave the failure to the pipeline, which renders it like any other...
                    continue;
                }

                if ($instance::class !== $middleware) {
                    continue;
                }

                $pipes[$key] = $instance;
                $terminators[$key] = method_exists($instance, 'terminate') ? $instance : false;

                foreach ($names as $name) {
                    $checked[] = $name;
                }
            }

            // Resolving may have registered hooks, so the instances are only trusted for the revision seen before it...
            if ($probes[0]($this->app) !== $revision) {
                $pipes = $this->middleware;
                $terminators = [];
                $checked = [];
            }
        }

        $this->globalMiddlewarePlan = [
            'app' => $this->app, 'middleware' => $this->middleware, 'revision' => $revision ?? null,
            'pipes' => $pipes, 'terminators' => $terminators, 'checked' => $checked,
        ];

        return $pipes;
    }

    /**
     * Determine if the shared global middleware is still what the container would resolve.
     *
     * @param  array  $plan
     * @return bool
     */
    private function globalMiddlewarePlanIsCurrent($plan)
    {
        if ($plan['terminators'] === []) {
            return true;
        }

        $probes = self::$containerProbes;

        if ($probes[0]($this->app) !== $plan['revision']) {
            return false;
        }

        return $probes[1]($this->app, $plan['checked']);
    }

    /**
     * Bootstrap the application for HTTP requests.
     *
     * @return void
     */
    public function bootstrap()
    {
        if (! $this->app->hasBeenBootstrapped()) {
            $this->app->bootstrapWith($this->bootstrappers());
        }
    }

    /**
     * Get the route dispatcher callback.
     *
     * @return \Closure
     */
    protected function dispatchToRouter()
    {
        return function ($request) {
            $this->app->instance('request', $request);

            return $this->router->dispatch($request);
        };
    }

    /**
     * Call the terminate method on any terminable middleware.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  \Illuminate\Http\Response  $response
     * @return void
     */
    public function terminate($request, $response)
    {
        $this->app['events']->dispatch(new Terminating);

        $this->terminateMiddleware($request, $response);

        $this->app->terminate();

        if ($this->requestStartedAt === null) {
            if ($this->requestStartedAtTime === null) {
                return;
            }

            if ($this->requestLifecycleDurationHandlers === []) {
                $this->requestStartedAtTime = null;

                return;
            }

            $this->requestStartedAt();
        }

        $this->requestStartedAt->setTimezone($this->app['config']->get('app.timezone') ?? 'UTC');

        foreach ($this->requestLifecycleDurationHandlers as ['threshold' => $threshold, 'handler' => $handler]) {
            $end ??= Carbon::now();

            if ($this->requestStartedAt->diffInMilliseconds($end) > $threshold) {
                $handler($this->requestStartedAt, $request, $response);
            }
        }

        $this->requestStartedAt = null;
        $this->requestStartedAtTime = null;
    }

    /**
     * Call the terminate method on any terminable middleware.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  \Illuminate\Http\Response  $response
     * @return void
     */
    protected function terminateMiddleware($request, $response)
    {
        if ($this->app->shouldSkipMiddleware()) {
            return;
        }

        $plan = $this->globalMiddlewarePlan;

        if ($plan === null || $plan['terminators'] === [] || $plan['app'] !== $this->app ||
            $plan['middleware'] !== $this->middleware || ! $this->globalMiddlewarePlanIsCurrent($plan)) {
            $plan = null;
        }

        foreach ($this->gatherRouteMiddleware($request) as $middleware) {
            $this->terminateNamedMiddleware($middleware, $request, $response);
        }

        foreach ($this->middleware as $key => $middleware) {
            if ($plan !== null && isset($plan['terminators'][$key])) {
                if ($plan['terminators'][$key] !== false) {
                    $plan['terminators'][$key]->terminate($request, $response);
                }

                continue;
            }

            $this->terminateNamedMiddleware($middleware, $request, $response);
        }
    }

    /**
     * Call the terminate method on the given middleware if it has one.
     *
     * @param  mixed  $middleware
     * @param  \Illuminate\Http\Request  $request
     * @param  \Illuminate\Http\Response  $response
     * @return void
     */
    private function terminateNamedMiddleware($middleware, $request, $response)
    {
        if (! is_string($middleware)) {
            return;
        }

        if (self::$stockMiddlewareParsers[static::class] ??=
            (new ReflectionMethod($this, 'parseMiddleware'))->class === self::class) {
            $separator = strpos($middleware, ':');
            $name = $separator === false ? $middleware : substr($middleware, 0, $separator);
        } else {
            [$name] = $this->parseMiddleware($middleware);
        }

        if (is_string($name) && $this->skipsTermination($name)) {
            return;
        }

        $instance = $this->app->make($name);

        if (method_exists($instance, 'terminate')) {
            $instance->terminate($request, $response);
        }
    }

    /**
     * Determine if the container can skip constructing the middleware because it has no termination hook.
     *
     * The container's answer is remembered while the bindings, resolution hooks
     * and constructor dependencies it was based on remain the same.
     *
     * @param  string  $name
     * @return bool
     */
    private function skipsTermination($name)
    {
        if (! $this->app instanceof Container) {
            return false;
        }

        $probes = self::containerProbes($this->app);

        if ($probes === null) {
            return $this->app->skipPlainMiddlewareTermination($name);
        }

        $revision = $probes[0]($this->app);

        if ($revision !== $this->terminationSkipsRevision || $this->app !== $this->terminationSkipsApp) {
            $this->terminationSkips = [];
            $this->terminationSkipsRevision = $revision;
            $this->terminationSkipsApp = $this->app;
        }

        if (isset($this->terminationSkips[$name])) {
            if ($probes[1]($this->app, [$name])) {
                foreach ($this->terminationSkips[$name] as $abstract => $instance) {
                    if ($this->app->getResolvedInstanceWithoutHooks($abstract) !== $instance) {
                        return $this->app->skipPlainMiddlewareTermination($name);
                    }
                }

                return true;
            }

            unset($this->terminationSkips[$name]);

            return $this->app->skipPlainMiddlewareTermination($name);
        }

        if (! $this->app->skipPlainMiddlewareTermination($name)) {
            return false;
        }

        $dependencies = self::stockMiddlewareDependencies()[$name] ?? null;

        if ($dependencies === null && (new ReflectionClass($name))->getConstructor() !== null) {
            return true;
        }

        $instances = [];

        foreach ($dependencies ?? [] as $abstract) {
            $instances[$abstract] = $this->app->getResolvedInstanceWithoutHooks($abstract);
        }

        if ($probes[0]($this->app) === $revision && $probes[1]($this->app, [$name])) {
            if (count($this->terminationSkips) >= 256) {
                $this->terminationSkips = [];
            }

            $this->terminationSkips[$name] = $instances;
        }

        return true;
    }

    /**
     * Register a callback to be invoked when the requests lifecycle duration exceeds a given amount of time.
     *
     * @param  \DateTimeInterface|\Carbon\CarbonInterval|float|int  $threshold
     * @param  callable  $handler
     * @return void
     */
    public function whenRequestLifecycleIsLongerThan($threshold, $handler)
    {
        $threshold = $threshold instanceof DateTimeInterface
            ? $this->secondsUntil($threshold) * 1000
            : $threshold;

        $threshold = $threshold instanceof CarbonInterval
            ? $threshold->totalMilliseconds
            : $threshold;

        $this->requestLifecycleDurationHandlers[] = [
            'threshold' => $threshold,
            'handler' => $handler,
        ];
    }

    /**
     * When the request being handled started.
     *
     * @return \Illuminate\Support\Carbon|null
     */
    public function requestStartedAt()
    {
        if ($this->requestStartedAt === null && $this->requestStartedAtTime !== null) {
            [$time, $timezone] = $this->requestStartedAtTime;

            $this->requestStartedAt = Carbon::createFromTimestamp($time, $timezone);
            $this->requestStartedAtTime = null;
        }

        return $this->requestStartedAt;
    }

    /**
     * Determine if a kernel class declares no methods of its own, so it cannot read state the kernel keeps lazily.
     *
     * @param  class-string  $class
     * @return bool
     */
    private static function keepsStockMethods($class)
    {
        static $classes = [];

        if (isset($classes[$class])) {
            return $classes[$class];
        }

        if ($class !== self::class) {
            foreach ((new ReflectionClass($class))->getMethods() as $method) {
                if ($method->class !== self::class) {
                    return $classes[$class] = false;
                }
            }
        }

        return $classes[$class] = true;
    }

    /**
     * Determine if the given class is loaded from the framework's own source.
     *
     * @param  class-string  $class
     * @return bool
     */
    private static function isFrameworkClass($class)
    {
        static $classes = [];

        if (! isset($classes[$class])) {
            $file = class_exists($class) ? (new ReflectionClass($class))->getFileName() : false;
            $root = realpath(dirname(__DIR__, 2));

            $classes[$class] = $file !== false && $root !== false &&
                str_starts_with((string) realpath($file), $root.DIRECTORY_SEPARATOR);
        }

        return $classes[$class];
    }

    /**
     * Get the closures that read the container state the kernel's middleware caches depend on.
     *
     * Returns null when the container is not a stock container, in which case nothing is cached.
     *
     * @param  mixed  $app
     * @return array{\Closure(\Illuminate\Container\Container): int, \Closure(\Illuminate\Container\Container, array): bool, \Closure(\Illuminate\Container\Container, array): bool}|null
     */
    private static function containerProbes($app)
    {
        if (! $app instanceof Container || Container::detectStockResolutionMode($app::class) === 0) {
            return null;
        }

        if (self::$containerProbes !== null) {
            return self::$containerProbes ?: null;
        }

        if (! property_exists(Container::class, 'resolutionCallbackRevision')) {
            self::$containerProbes = [];

            return null;
        }

        return self::$containerProbes = [
            // The revision changes whenever a resolution callback is registered or the container is flushed...
            Closure::bind(static fn (Container $container): int => $container->resolutionCallbackRevision, null, Container::class),

            // Determine if none of the given classes are bound, aliased, extended or contextually configured...
            Closure::bind(static function (Container $container, array $abstracts): bool {
                foreach ($abstracts as $abstract) {
                    if (isset($container->bindings[$abstract]) || isset($container->instances[$abstract]) ||
                        isset($container->aliases[$abstract]) || isset($container->extenders[$abstract]) ||
                        isset($container->contextual[$abstract]) ||
                        ($container instanceof \Illuminate\Foundation\Application && isset($container->deferredServices[$abstract]))) {
                        return false;
                    }
                }

                return true;
            }, null, Container::class),

            // Determine if resolving any of the given classes would invoke a resolution callback...
            Closure::bind(static function (Container $container, array $abstracts): bool {
                if ($container->globalBeforeResolvingCallbacks !== [] ||
                    $container->globalResolvingCallbacks !== [] ||
                    $container->globalAfterResolvingCallbacks !== []) {
                    return true;
                }

                foreach ([$container->beforeResolvingCallbacks, $container->resolvingCallbacks, $container->afterResolvingCallbacks] as $callbacks) {
                    foreach ($callbacks as $type => $_) {
                        foreach ($abstracts as $abstract) {
                            if (! is_string($type) || $type === $abstract || is_a($abstract, $type, true)) {
                                return true;
                            }
                        }
                    }
                }

                return false;
            }, null, Container::class),
        ];
    }

    /**
     * Get the constructor dependencies the container requires to be resolved before it skips constructing stock middleware.
     *
     * @return array<class-string, list<class-string>>
     */
    private static function stockMiddlewareDependencies()
    {
        if (self::$stockMiddlewareDependencies === null) {
            $reflection = new ReflectionClass(Container::class);

            self::$stockMiddlewareDependencies = $reflection->hasConstant('STOCK_MIDDLEWARE_DEPENDENCIES')
                ? (array) $reflection->getConstant('STOCK_MIDDLEWARE_DEPENDENCIES')
                : [];
        }

        return self::$stockMiddlewareDependencies;
    }

    /**
     * Gather the route middleware for the given request.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return array
     */
    protected function gatherRouteMiddleware($request)
    {
        if ($route = $request->route()) {
            return $this->router->gatherRouteMiddleware($route);
        }

        return [];
    }

    /**
     * Parse a middleware string to get the name and parameters.
     *
     * @param  string  $middleware
     * @return array
     */
    protected function parseMiddleware($middleware)
    {
        if (is_string($middleware) && ! str_contains($middleware, ':')) {
            return [$middleware, []];
        }

        [$name, $parameters] = array_pad(explode(':', $middleware, 2), 2, []);

        if (is_string($parameters)) {
            $parameters = explode(',', $parameters);
        }

        return [$name, $parameters];
    }

    /**
     * Determine if the kernel has a given middleware.
     *
     * @param  string  $middleware
     * @return bool
     */
    public function hasMiddleware($middleware)
    {
        return in_array($middleware, $this->middleware);
    }

    /**
     * Add a new middleware to the beginning of the stack if it does not already exist.
     *
     * @param  string  $middleware
     * @return $this
     */
    public function prependMiddleware($middleware)
    {
        if (array_search($middleware, $this->middleware) === false) {
            array_unshift($this->middleware, $middleware);
        }

        return $this;
    }

    /**
     * Add a new middleware to end of the stack if it does not already exist.
     *
     * @param  string  $middleware
     * @return $this
     */
    public function pushMiddleware($middleware)
    {
        if (array_search($middleware, $this->middleware) === false) {
            $this->middleware[] = $middleware;
        }

        return $this;
    }

    /**
     * Prepend the given middleware to the given middleware group.
     *
     * @param  string  $group
     * @param  string  $middleware
     * @return $this
     *
     * @throws \InvalidArgumentException
     */
    public function prependMiddlewareToGroup($group, $middleware)
    {
        if (! isset($this->middlewareGroups[$group])) {
            throw new InvalidArgumentException("The [{$group}] middleware group has not been defined.");
        }

        if (array_search($middleware, $this->middlewareGroups[$group]) === false) {
            array_unshift($this->middlewareGroups[$group], $middleware);
        }

        $this->syncMiddlewareToRouter();

        return $this;
    }

    /**
     * Append the given middleware to the given middleware group.
     *
     * @param  string  $group
     * @param  string  $middleware
     * @return $this
     *
     * @throws \InvalidArgumentException
     */
    public function appendMiddlewareToGroup($group, $middleware)
    {
        if (! isset($this->middlewareGroups[$group])) {
            throw new InvalidArgumentException("The [{$group}] middleware group has not been defined.");
        }

        if (array_search($middleware, $this->middlewareGroups[$group]) === false) {
            $this->middlewareGroups[$group][] = $middleware;
        }

        $this->syncMiddlewareToRouter();

        return $this;
    }

    /**
     * Prepend the given middleware to the middleware priority list.
     *
     * @param  string  $middleware
     * @return $this
     */
    public function prependToMiddlewarePriority($middleware)
    {
        if (! in_array($middleware, $this->middlewarePriority)) {
            array_unshift($this->middlewarePriority, $middleware);
        }

        $this->syncMiddlewareToRouter();

        return $this;
    }

    /**
     * Append the given middleware to the middleware priority list.
     *
     * @param  string  $middleware
     * @return $this
     */
    public function appendToMiddlewarePriority($middleware)
    {
        if (! in_array($middleware, $this->middlewarePriority)) {
            $this->middlewarePriority[] = $middleware;
        }

        $this->syncMiddlewareToRouter();

        return $this;
    }

    /**
     * Add the given middleware to the middleware priority list before other middleware.
     *
     * @param  array|string  $before
     * @param  string  $middleware
     * @return $this
     */
    public function addToMiddlewarePriorityBefore($before, $middleware)
    {
        return $this->addToMiddlewarePriorityRelative($before, $middleware, after: false);
    }

    /**
     * Add the given middleware to the middleware priority list after other middleware.
     *
     * @param  array|string  $after
     * @param  string  $middleware
     * @return $this
     */
    public function addToMiddlewarePriorityAfter($after, $middleware)
    {
        return $this->addToMiddlewarePriorityRelative($after, $middleware);
    }

    /**
     * Add the given middleware to the middleware priority list relative to other middleware.
     *
     * @param  string|array  $existing
     * @param  string  $middleware
     * @param  bool  $after
     * @return $this
     */
    protected function addToMiddlewarePriorityRelative($existing, $middleware, $after = true)
    {
        if (! in_array($middleware, $this->middlewarePriority)) {
            $index = null;

            foreach ((array) $existing as $existingMiddleware) {
                if (in_array($existingMiddleware, $this->middlewarePriority)) {
                    $middlewareIndex = array_search($existingMiddleware, $this->middlewarePriority);

                    if ($after && (is_null($index) || $middlewareIndex >= $index)) {
                        $index = $middlewareIndex + 1;
                    } elseif ($after === false && (is_null($index) || $middlewareIndex < $index)) {
                        $index = $middlewareIndex;
                    }
                }
            }

            if (is_null($index) || $index === count($this->middlewarePriority)) {
                $this->middlewarePriority[] = $middleware;
            } else {
                array_splice($this->middlewarePriority, $index, 0, $middleware);
            }
        }

        $this->syncMiddlewareToRouter();

        return $this;
    }

    /**
     * Sync the current state of the middleware to the router.
     *
     * @return void
     */
    protected function syncMiddlewareToRouter()
    {
        $this->router->middlewarePriority = $this->middlewarePriority;

        foreach ($this->middlewareGroups as $key => $middleware) {
            $this->router->middlewareGroup($key, $middleware);
        }

        foreach (array_merge($this->routeMiddleware, $this->middlewareAliases) as $key => $middleware) {
            $this->router->aliasMiddleware($key, $middleware);
        }
    }

    /**
     * Get the priority-sorted list of middleware.
     *
     * @return array
     */
    public function getMiddlewarePriority()
    {
        return $this->middlewarePriority;
    }

    /**
     * Get the bootstrap classes for the application.
     *
     * @return array
     */
    protected function bootstrappers()
    {
        return $this->bootstrappers;
    }

    /**
     * Report the exception to the exception handler.
     *
     * @return void
     */
    protected function reportException(Throwable $e)
    {
        $this->app[ExceptionHandler::class]->report($e);
    }

    /**
     * Render the exception to a response.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Symfony\Component\HttpFoundation\Response
     */
    protected function renderException($request, Throwable $e)
    {
        return $this->app[ExceptionHandler::class]->render($request, $e);
    }

    /**
     * Get the application's global middleware.
     *
     * @return array<int, class-string|string>
     */
    public function getGlobalMiddleware()
    {
        return $this->middleware;
    }

    /**
     * Set the application's global middleware.
     *
     * @return $this
     */
    public function setGlobalMiddleware(array $middleware)
    {
        $this->middleware = $middleware;

        $this->syncMiddlewareToRouter();

        return $this;
    }

    /**
     * Get the application's route middleware groups.
     *
     * @return array<string, array<int, class-string|string>>
     */
    public function getMiddlewareGroups()
    {
        return $this->middlewareGroups;
    }

    /**
     * Set the application's middleware groups.
     *
     * @return $this
     */
    public function setMiddlewareGroups(array $groups)
    {
        $this->middlewareGroups = $groups;

        $this->syncMiddlewareToRouter();

        return $this;
    }

    /**
     * Get the application's route middleware aliases.
     *
     * @return array
     *
     * @deprecated
     */
    public function getRouteMiddleware()
    {
        return $this->getMiddlewareAliases();
    }

    /**
     * Get the application's route middleware aliases.
     *
     * @return array
     */
    public function getMiddlewareAliases()
    {
        return array_merge($this->routeMiddleware, $this->middlewareAliases);
    }

    /**
     * Set the application's route middleware aliases.
     *
     * @return $this
     */
    public function setMiddlewareAliases(array $aliases)
    {
        $this->middlewareAliases = $aliases;

        $this->syncMiddlewareToRouter();

        return $this;
    }

    /**
     * Set the application's middleware priority.
     *
     * @return $this
     */
    public function setMiddlewarePriority(array $priority)
    {
        $this->middlewarePriority = $priority;

        $this->syncMiddlewareToRouter();

        return $this;
    }

    /**
     * Get the Laravel application instance.
     *
     * @return \Illuminate\Contracts\Foundation\Application
     */
    public function getApplication()
    {
        return $this->app;
    }

    /**
     * Set the Laravel application instance.
     *
     * @return $this
     */
    public function setApplication(Application $app)
    {
        $this->app = $app;

        return $this;
    }
}
