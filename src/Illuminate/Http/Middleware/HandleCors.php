<?php

namespace Illuminate\Http\Middleware;

use Closure;
use Fruitcake\Cors\CorsService;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Request;
use ReflectionMethod;

use function is_string;
use function str_starts_with;
use function strpos;
use function substr;
use function trim;

class HandleCors
{
    /**
     * The container instance.
     *
     * @var \Illuminate\Contracts\Container\Container
     */
    protected $container;

    /**
     * The CORS service instance.
     *
     * @var \Fruitcake\Cors\CorsService
     */
    protected $cors;

    /**
     * All of the registered skip callbacks.
     *
     * @var array<int, \Closure(\Illuminate\Http\Request): bool>
     */
    protected static $skipCallbacks = [];

    /**
     * The CORS configuration last given to the CORS service.
     *
     * @var array|null
     */
    private $appliedOptions;

    /**
     * The normalized path patterns for the last configured paths and host.
     *
     * @var array{0: mixed, 1: string, 2: list<string>, 3: list<string>}|null
     */
    private $pathPatterns;

    /**
     * Whether each request class keeps the stock full URL methods.
     *
     * @var array<class-string, bool>
     */
    private static $stockFullUrlRequests = [];

    /**
     * Whether each middleware class keeps the stock getPathsByHost method.
     *
     * @var array<class-string, bool>
     */
    private static $stockPathResolvers = [];

    /**
     * Create a new middleware instance.
     */
    public function __construct(Container $container, CorsService $cors)
    {
        $this->container = $container;
        $this->cors = $cors;
    }

    /**
     * Handle the incoming request.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    public function handle($request, Closure $next)
    {
        foreach (static::$skipCallbacks as $callback) {
            if ($callback($request)) {
                return $next($request);
            }
        }

        if (! $this->hasMatchingPath($request)) {
            return $next($request);
        }

        $this->configureCorsService();

        if ($this->cors->isPreflightRequest($request)) {
            $response = $this->cors->handlePreflightRequest($request);

            $this->cors->varyHeader($response, 'Access-Control-Request-Method');

            return $response;
        }

        $response = $next($request);

        if ($request->getMethod() === 'OPTIONS') {
            $this->cors->varyHeader($response, 'Access-Control-Request-Method');
        }

        return $this->cors->addActualRequestHeaders($response, $request);
    }

    /**
     * Give the CORS service the current configuration.
     *
     * An instance that handles several requests applies the configuration once,
     * and starts from a newly resolved service whenever the configuration changes,
     * so the service never carries options over from an earlier configuration.
     */
    private function configureCorsService(): void
    {
        $options = $this->container['config']->get('cors', []);

        if ($this->appliedOptions !== null) {
            if ($options === $this->appliedOptions) {
                return;
            }

            $this->cors = $this->container->make(CorsService::class);
        }

        $this->cors->setOptions($options);

        $this->appliedOptions = $options;
    }

    /**
     * Get the path from the configuration to determine if the CORS service should run.
     */
    protected function hasMatchingPath(Request $request): bool
    {
        $host = $request->getHost();

        if (static::class !== self::class && ! (self::$stockPathResolvers[static::class] ??=
            (new ReflectionMethod($this, 'getPathsByHost'))->class === self::class)) {
            return $this->requestMatchesAnyPath($request, $this->normalizePaths($this->getPathsByHost($host), false));
        }

        $paths = $this->container['config']->get('cors.paths', []);

        if ($this->pathPatterns === null || $this->pathPatterns[0] !== $paths || $this->pathPatterns[1] !== $host) {
            $patterns = $paths[$host] ?? array_filter($paths, function ($path): bool {
                return is_string($path);
            });

            $this->pathPatterns = [$paths, $host, ...$this->normalizePaths($patterns, true)];
        }

        return $this->requestMatchesAnyPath($request, [$this->pathPatterns[2], $this->pathPatterns[3]]);
    }

    /**
     * Trim the configured paths and select the ones that could match a full URL.
     *
     * @param  iterable  $paths
     * @return array{list<string>, list<string>}
     */
    private function normalizePaths($paths, bool $filterFullUrlPatterns): array
    {
        $patterns = [];
        $fullUrlPatterns = [];

        foreach ($paths as $path) {
            if ($path !== '/') {
                $path = trim($path, '/');
            }

            $patterns[] = $path;

            if (! $filterFullUrlPatterns || self::mayMatchFullUrl($path)) {
                $fullUrlPatterns[] = $path;
            }
        }

        return [$patterns, $fullUrlPatterns];
    }

    /**
     * Determine if the request matches any of the given path patterns.
     *
     * @param  array{list<string>, list<string>}  $patterns
     */
    private function requestMatchesAnyPath(Request $request, array $patterns): bool
    {
        [$paths, $fullUrlPaths] = $patterns;

        if ($paths === []) {
            return false;
        }

        // A full URL always starts with its scheme, so only patterns that could match one are checked against it...
        if ($fullUrlPaths !== $paths && ! (self::$stockFullUrlRequests[$request::class] ??= self::keepsStockFullUrl($request))) {
            $fullUrlPaths = $paths;
        }

        if ($fullUrlPaths !== [] && $request->fullUrlIs(...$fullUrlPaths)) {
            return true;
        }

        return $request->is(...$paths);
    }

    /**
     * Determine if a path pattern could match a full URL, which always starts with "http://" or "https://".
     */
    private static function mayMatchFullUrl(string $pattern): bool
    {
        $wildcard = strpos($pattern, '*');

        $literal = $wildcard === false ? $pattern : substr($pattern, 0, $wildcard);

        return str_starts_with('http://', $literal) || str_starts_with('https://', $literal) ||
            str_starts_with($literal, 'http://') || str_starts_with($literal, 'https://');
    }

    /**
     * Determine if the request class builds its full URL with the stock request methods.
     */
    private static function keepsStockFullUrl(Request $request): bool
    {
        foreach (['fullUrlIs', 'fullUrl', 'url', 'getUri', 'getSchemeAndHttpHost', 'getScheme'] as $method) {
            $class = (new ReflectionMethod($request, $method))->class;

            if ($class !== Request::class && $class !== \Symfony\Component\HttpFoundation\Request::class) {
                return false;
            }
        }

        return true;
    }

    /**
     * Get the CORS paths for the given host.
     *
     * @return array
     */
    protected function getPathsByHost(string $host)
    {
        $paths = $this->container['config']->get('cors.paths', []);

        return $paths[$host] ?? array_filter($paths, function ($path): bool {
            return is_string($path);
        });
    }

    /**
     * Register a callback that instructs the middleware to be skipped.
     *
     * @return void
     */
    public static function skipWhen(Closure $callback)
    {
        static::$skipCallbacks[] = $callback;
    }

    /**
     * Flush the middleware's global state.
     *
     * @return void
     */
    public static function flushState()
    {
        static::$skipCallbacks = [];
    }
}
