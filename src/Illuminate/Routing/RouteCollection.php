<?php

namespace Illuminate\Routing;

use Illuminate\Container\Container;
use Illuminate\Http\Request;
use Illuminate\Routing\Matching\HostValidator;
use Illuminate\Routing\Matching\MethodValidator;
use Illuminate\Routing\Matching\SchemeValidator;
use Illuminate\Routing\Matching\UriValidator;
use Symfony\Component\Routing\CompiledRoute;

use function array_key_exists;
use function array_slice;
use function count;
use function in_array;
use function is_array;
use function is_null;
use function strlen;

class RouteCollection extends AbstractRouteCollection
{
    /**
     * An array of the routes keyed by method.
     *
     * @var array
     */
    protected $routes = [];

    /**
     * Domain routes keyed by method, used to maintain domain-first ordering.
     *
     * @var array
     */
    protected $domainRoutes = [];

    /**
     * A flattened array of all of the routes.
     *
     * @var \Illuminate\Routing\Route[]
     */
    protected $allRoutes = [];

    /**
     * Domain routes in the flattened array, used to maintain domain-first ordering.
     *
     * @var \Illuminate\Routing\Route[]
     */
    protected $allDomainRoutes = [];

    /**
     * A look-up table of routes by their names.
     *
     * @var \Illuminate\Routing\Route[]
     */
    protected $nameList = [];

    /**
     * A look-up table of routes by controller action.
     *
     * @var \Illuminate\Routing\Route[]
     */
    protected $actionList = [];

    /**
     * Indexes of warmed routes, keyed by HTTP method.
     *
     * Cleared whenever the collection changes. False marks a method whose routes must always be scanned.
     *
     * @var array<string, array{leading: array<array-key, \Illuminate\Routing\Route>, routes: list<\Illuminate\Routing\Route>, exact: array<string, int|list<int>>, paths: array<string, int|list<int>>, always: list<int>}|false>
     */
    private array $routeIndexes = [];

    /**
     * Add a Route instance to the collection.
     *
     * @return \Illuminate\Routing\Route
     */
    public function add(Route $route)
    {
        $this->addToCollections($route);

        $this->addLookups($route);

        $this->routeIndexes = [];

        return $route;
    }

    /**
     * Add the given route to the arrays of routes.
     *
     * @param  \Illuminate\Routing\Route  $route
     * @return void
     */
    protected function addToCollections($route)
    {
        $methods = $route->methods();
        $domainAndUri = $route->getDomain().$route->uri();
        $allRoutesKey = implode('|', $methods).$domainAndUri;

        if ($route->getDomain()) {
            foreach ($methods as $method) {
                $this->domainRoutes[$method][$domainAndUri] = $route;
            }

            $this->allDomainRoutes[$allRoutesKey] = $route;
        } else {
            foreach ($methods as $method) {
                $this->routes[$method][$domainAndUri] = $route;
            }

            $this->allRoutes[$allRoutesKey] = $route;
        }
    }

    /**
     * Add the route to any look-up tables if necessary.
     *
     * @param  \Illuminate\Routing\Route  $route
     * @return void
     */
    protected function addLookups($route)
    {
        // If the route has a name, we will add it to the name look-up table, so that we
        // will quickly be able to find the route associated with a name and not have
        // to iterate through every route every time we need to find a named route.
        if (($name = $route->getName()) && ! $this->inNameLookup($name)) {
            $this->nameList[$name] = $route;
        }

        // When the route is routing to a controller we will also store the action that
        // is used by the route. This will let us reverse route to controllers while
        // processing a request and easily generate URLs to the given controllers.
        $action = $route->getAction();

        if (($controller = $action['controller'] ?? null) && ! $this->inActionLookup($controller)) {
            $this->addToActionList($action, $route);
        }
    }

    /**
     * Add a route to the controller action dictionary.
     *
     * @param  array  $action
     * @param  \Illuminate\Routing\Route  $route
     * @return void
     */
    protected function addToActionList($action, $route)
    {
        $this->actionList[trim($action['controller'], '\\')] = $route;
    }

    /**
     * Determine if the given controller is in the action lookup table.
     *
     * @param  string  $controller
     * @return bool
     */
    protected function inActionLookup($controller)
    {
        return array_key_exists($controller, $this->actionList);
    }

    /**
     * Determine if the given name is in the name lookup table.
     *
     * @param  string  $name
     * @return bool
     */
    protected function inNameLookup($name)
    {
        return array_key_exists($name, $this->nameList);
    }

    /**
     * Refresh the name look-up table.
     *
     * This is done in case any names are fluently defined or if routes are overwritten.
     *
     * @return void
     */
    public function refreshNameLookups()
    {
        $this->nameList = [];
        $this->routeIndexes = [];

        foreach ($this->allDomainRoutes + $this->allRoutes as $route) {
            if (($name = $route->getName()) && ! $this->inNameLookup($name)) {
                $this->nameList[$name] = $route;
            }
        }
    }

    /**
     * Refresh the action look-up table.
     *
     * This is done in case any actions are overwritten with new controllers.
     *
     * @return void
     */
    public function refreshActionLookups()
    {
        $this->actionList = [];
        $this->routeIndexes = [];

        foreach ($this->allDomainRoutes + $this->allRoutes as $route) {
            if (($controller = $route->getAction()['controller'] ?? null) && ! $this->inActionLookup($controller)) {
                $this->addToActionList($route->getAction(), $route);
            }
        }
    }

    /**
     * Find the first route matching a given request.
     *
     * @return \Illuminate\Routing\Route
     *
     * @throws \Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException
     * @throws \Symfony\Component\HttpKernel\Exception\NotFoundHttpException
     */
    public function match(Request $request)
    {
        $method = $request->getMethod();

        // First, we will see if we can find a matching route for this current request
        // method. If we can, great, we can just return it so that it can be called
        // by the consumer. Otherwise we will check for routes with another verb.
        $index = $this->canUseRouteIndex($request) ? $this->routeIndex($method) : null;

        $route = $index !== null
            ? $this->matchIndexedRoutes($index, $request)
            : $this->matchAgainstRoutes($this->get($method), $request);

        return $this->handleMatchedRoute($request, $route);
    }

    /**
     * Determine if any routes match on another HTTP verb.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return array
     */
    protected function checkForAlternateVerbs($request)
    {
        if (! $request instanceof Request || ! $this->canUseRouteIndex($request)) {
            return parent::checkForAlternateVerbs($request);
        }

        $others = [];

        foreach (array_diff(Router::$verbs, [$request->getMethod()]) as $method) {
            $index = $this->routeIndex($method);

            $route = $index === null
                ? $this->matchAgainstRoutes($this->get($method), $request, false)
                : ($this->matchAgainstRoutes($index['leading'], $request, false) ??
                    $this->matchAgainstRoutes($this->indexedCandidates($index, $request) ?? $index['routes'], $request, false));

            if (! is_null($route)) {
                $others[] = $method;
            }
        }

        return $others;
    }

    /**
     * Determine if the path index may be used to select candidate routes.
     */
    private function canUseRouteIndex(Request $request): bool
    {
        return $this::class === self::class && $request::class === Request::class && $this->usesDefaultValidators();
    }

    /**
     * Get the warmed route index for the given method, building it when possible.
     *
     * @return array{leading: array<array-key, \Illuminate\Routing\Route>, routes: list<\Illuminate\Routing\Route>, exact: array<string, int|list<int>>, paths: array<string, int|list<int>>, always: list<int>}|null
     */
    private function routeIndex(string $method): ?array
    {
        $index = $this->routeIndexes[$method] ?? null;

        if ($index !== null) {
            return $index ?: null;
        }

        $routes = $this->get($method);

        // Small collections are matched faster by a plain scan.
        $index = count($routes) < 64 ? false : $this->buildRouteIndex($routes);

        if ($index !== null) {
            $this->routeIndexes[$method] = $index;
        }

        return $index ?: null;
    }

    /**
     * Match the first few routes normally before consulting the path index.
     *
     * @param  array{leading: array<array-key, \Illuminate\Routing\Route>, routes: list<\Illuminate\Routing\Route>, exact: array<string, int|list<int>>, paths: array<string, int|list<int>>, always: list<int>}  $index
     */
    private function matchIndexedRoutes(array $index, Request $request): ?Route
    {
        $first = $this->matchAgainstRoutes($index['leading'], $request);

        if ($first && ! $first->isFallback) {
            return $first;
        }

        $route = $this->matchAgainstRoutes($this->indexedCandidates($index, $request) ?? $index['routes'], $request);

        return $route && ! $route->isFallback ? $route : ($first ?? $route);
    }

    /**
     * Select the indexed routes that could match the request path, preserving registration order.
     *
     * Returns null when every indexed route must be considered.
     *
     * @param  array{leading: array<array-key, \Illuminate\Routing\Route>, routes: list<\Illuminate\Routing\Route>, exact: array<string, int|list<int>>, paths: array<string, int|list<int>>, always: list<int>}  $index
     * @return list<\Illuminate\Routing\Route>|null
     */
    private function indexedCandidates(array $index, Request $request): ?array
    {
        // This must mirror the subject string used by the UriValidator.
        $path = rawurldecode(rtrim($request->getPathInfo(), '/') ?: '/');

        if (preg_match('//u', $path) !== 1) {
            return null;
        }

        $matches = $index['always'];

        if (isset($index['exact'][$path])) {
            array_push($matches, ...(array) $index['exact'][$path]);
        }

        $paths = $index['paths'];
        $prefix = $path;

        do {
            if (isset($paths[$prefix])) {
                array_push($matches, ...(array) $paths[$prefix]);
            }

            $separator = strrpos($prefix, '/');
            $prefix = $separator === false ? '' : substr($prefix, 0, $separator);
        } while ($prefix !== '');

        sort($matches, SORT_NUMERIC);

        $routes = $index['routes'];
        $candidates = [];

        foreach ($matches as $position) {
            $candidates[] = $routes[$position];
        }

        return $candidates;
    }

    /**
     * Index every route after the leading routes by the literal path prefix its compiled pattern requires.
     *
     * A route is filed under a "/" delimited prefix that every path it can match must contain. Routes
     * whose pattern does not have that shape are kept as candidates for every request. Returns null
     * while routes remain uncompiled, and false when the index must not be used for the routes.
     *
     * @param  array<array-key, \Illuminate\Routing\Route>  $routes
     * @return array{leading: array<array-key, \Illuminate\Routing\Route>, routes: list<\Illuminate\Routing\Route>, exact: array<string, int|list<int>>, paths: array<string, int|list<int>>, always: list<int>}|false|null
     */
    private function buildRouteIndex(array $routes): array|false|null
    {
        foreach ($routes as $route) {
            if ($route::class !== Route::class) {
                return false;
            }
        }

        $index = [
            'leading' => array_slice($routes, 0, 16, true),
            'routes' => array_values(array_slice($routes, 16, null, true)),
            'exact' => [],
            'paths' => [],
            'always' => [],
        ];

        // Do not eagerly compile routes: compilation stays lazy, exactly as with a full scan.
        foreach ($index['routes'] as $route) {
            if (! $route->compiled instanceof CompiledRoute || $route->compiled::class !== CompiledRoute::class) {
                return null;
            }
        }

        foreach ($index['routes'] as $position => $route) {
            [$bucket, $key] = $this->routeIndexKey($route->compiled);

            if ($bucket === 'always') {
                $index['always'][] = $position;

                continue;
            }

            // Most prefixes identify just one route. Allocate a list only on collision.
            if (! isset($index[$bucket][$key])) {
                $index[$bucket][$key] = $position;
            } else {
                if (! is_array($index[$bucket][$key])) {
                    $index[$bucket][$key] = [$index[$bucket][$key]];
                }

                $index[$bucket][$key][] = $position;
            }
        }

        return $index;
    }

    /**
     * Determine the index bucket and path prefix for a compiled route.
     *
     * @return array{'exact'|'paths'|'always', string}
     */
    private function routeIndexKey(CompiledRoute $compiled): array
    {
        try {
            $prefix = $compiled->getStaticPrefix();
            $regex = $compiled->getRegex();
        } catch (\Error) {
            return ['always', ''];
        }

        $start = '{^'.preg_quote($prefix);

        if ($prefix === '' || $prefix[0] !== '/' || ! str_starts_with($regex, $start) ||
            ! str_ends_with($regex, '$}sDu') || preg_match('//u', $prefix) !== 1) {
            return ['always', ''];
        }

        $suffix = substr($regex, strlen($start), -5);

        // A fully literal pattern only matches its own path.
        if ($suffix === '') {
            return ['exact', $prefix];
        }

        // The prefix is followed by a literal "/" (or ends the path when an optional group is skipped).
        if ((str_starts_with($suffix, '/') && ! in_array($suffix[1] ?? '', ['?', '*', '+', '{'], true)) ||
            str_starts_with($suffix, '(?:/(?P<')) {
            return ['paths', $prefix];
        }

        // Otherwise the prefix ends mid-segment, so file the route under the enclosing segment.
        $prefix = substr($prefix, 0, (int) strrpos($prefix, '/'));

        return $prefix === '' ? ['always', ''] : ['paths', $prefix];
    }

    /**
     * Custom validators must continue to receive every route in registration order.
     */
    private function usesDefaultValidators(): bool
    {
        return is_array(Route::$validators) && array_map('get_debug_type', Route::$validators) === [
            UriValidator::class, MethodValidator::class, SchemeValidator::class, HostValidator::class,
        ];
    }

    /**
     * Get routes from the collection by method.
     *
     * @param  string|null  $method
     * @return \Illuminate\Routing\Route[]
     */
    public function get($method = null)
    {
        if (is_null($method)) {
            return $this->getRoutes();
        }

        $domainRoutes = $this->domainRoutes[$method] ?? [];
        $routes = $this->routes[$method] ?? [];

        if ($domainRoutes === []) {
            return $routes;
        }

        return $routes === [] ? $domainRoutes : $domainRoutes + $routes;
    }

    /**
     * Determine if the route collection contains a given named route.
     *
     * @param  string  $name
     * @return bool
     */
    public function hasNamedRoute($name)
    {
        return ! is_null($this->getByName($name));
    }

    /**
     * Get a route instance by its name.
     *
     * @param  string  $name
     * @return \Illuminate\Routing\Route|null
     */
    public function getByName($name)
    {
        return $this->nameList[$name] ?? null;
    }

    /**
     * Get a route instance by its controller action.
     *
     * @param  string  $action
     * @return \Illuminate\Routing\Route|null
     */
    public function getByAction($action)
    {
        return $this->actionList[$action] ?? null;
    }

    /**
     * Get all of the routes in the collection.
     *
     * @return \Illuminate\Routing\Route[]
     */
    public function getRoutes()
    {
        return array_values($this->allDomainRoutes + $this->allRoutes);
    }

    /**
     * Get all of the routes keyed by their HTTP verb / method.
     *
     * @return array
     */
    public function getRoutesByMethod()
    {
        $result = $this->domainRoutes;

        foreach ($this->routes as $method => $routes) {
            $result[$method] = ($result[$method] ?? []) + $routes;
        }

        return $result;
    }

    /**
     * Get all of the routes keyed by their name.
     *
     * @return \Illuminate\Routing\Route[]
     */
    public function getRoutesByName()
    {
        return $this->nameList;
    }

    /**
     * Convert the collection to a Symfony RouteCollection instance.
     *
     * @return \Symfony\Component\Routing\RouteCollection
     */
    public function toSymfonyRouteCollection()
    {
        $symfonyRoutes = parent::toSymfonyRouteCollection();

        $this->refreshNameLookups();

        return $symfonyRoutes;
    }

    /**
     * Convert the collection to a CompiledRouteCollection instance.
     *
     * @return \Illuminate\Routing\CompiledRouteCollection
     */
    public function toCompiledRouteCollection(Router $router, Container $container)
    {
        ['compiled' => $compiled, 'attributes' => $attributes] = $this->compile();

        return (new CompiledRouteCollection($compiled, $attributes))
            ->setRouter($router)
            ->setContainer($container);
    }
}
