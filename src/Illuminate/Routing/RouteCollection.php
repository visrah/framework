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
     * Path indexes of the routes, keyed by HTTP method.
     *
     * Built on first match and cleared whenever the collection changes. False marks a method whose
     * routes must always be scanned.
     *
     * @var array<string, array{leading: array<array-key, \Illuminate\Routing\Route>, routes: list<\Illuminate\Routing\Route>, compiled: list<\Symfony\Component\Routing\CompiledRoute>, regexes: list<string>, prefixes: list<string>, exact: array<string, int|list<int>>, paths: array<string, int|list<int>>, always: list<int>}|false>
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
        $route = $this->canUseRouteIndex($request)
            ? $this->matchIndexedRoutes($method, $request)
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
            if (! is_null($this->matchIndexedRoutes($method, $request, false))) {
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
     * Get the route index for the given method, building it on first use.
     *
     * @return array{leading: array<array-key, \Illuminate\Routing\Route>, routes: list<\Illuminate\Routing\Route>, compiled: list<\Symfony\Component\Routing\CompiledRoute>, regexes: list<string>, prefixes: list<string>, exact: array<string, int|list<int>>, paths: array<string, int|list<int>>, always: list<int>}|null
     */
    private function routeIndex(string $method): ?array
    {
        $index = $this->routeIndexes[$method] ??= $this->buildRouteIndex($this->get($method));

        return $index ?: null;
    }

    /**
     * Match the request against the routes of one method, using the path index when available.
     *
     * The index only narrows the routes that are checked. A candidate whose compiled pattern was
     * replaced, or a request no indexed route answers, is checked against the routes as they are
     * now, so a route rewritten at runtime is never answered from a stale index.
     */
    private function matchIndexedRoutes(string $method, Request $request, bool $includingMethod = true): ?Route
    {
        $index = $this->routeIndex($method);

        if ($index === null) {
            return $this->matchAgainstRoutes($this->get($method), $request, $includingMethod);
        }

        $first = $this->matchAgainstRoutes($index['leading'], $request, $includingMethod);

        if ($first && ! $first->isFallback) {
            return $first;
        }

        $candidates = $this->indexedCandidates($index, $request);

        if ($candidates === false) {
            unset($this->routeIndexes[$method]);

            return $this->matchAgainstRoutes($this->get($method), $request, $includingMethod);
        }

        $route = $this->matchAgainstRoutes($candidates ?? $index['routes'], $request, $includingMethod);

        if ($route && ! $route->isFallback) {
            return $route;
        }

        // Before answering with a fallback, 404 or 405, confirm every indexed pattern is unchanged.
        if ($candidates !== null && ! $this->routeIndexIsCurrent($index)) {
            unset($this->routeIndexes[$method]);

            return $this->matchAgainstRoutes($this->get($method), $request, $includingMethod);
        }

        return $first ?? $route;
    }

    /**
     * Determine if every indexed route still has the compiled pattern it was indexed with.
     *
     * The static prefix is part of the same compiled pattern, so comparing the regex is enough.
     *
     * @param  array{routes: list<\Illuminate\Routing\Route>, regexes: list<string>}  $index
     */
    private function routeIndexIsCurrent(array $index): bool
    {
        $regexes = $index['regexes'];

        foreach ($index['routes'] as $position => $route) {
            $compiled = $route->compiled;

            if (! $compiled instanceof CompiledRoute || $compiled->getRegex() !== $regexes[$position]) {
                return false;
            }
        }

        return true;
    }

    /**
     * Select the indexed routes that could match the request path, preserving registration order.
     *
     * Returns null when every indexed route must be considered, and false when a candidate's
     * compiled pattern was replaced since the index was built.
     *
     * @param  array{routes: list<\Illuminate\Routing\Route>, compiled: list<\Symfony\Component\Routing\CompiledRoute>, exact: array<string, int|list<int>>, paths: array<string, int|list<int>>, always: list<int>}  $index
     * @return list<\Illuminate\Routing\Route>|false|null
     */
    private function indexedCandidates(array $index, Request $request): array|false|null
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
        $compiled = $index['compiled'];
        $candidates = [];

        foreach ($matches as $position) {
            $route = $routes[$position];

            if ($route->compiled !== $compiled[$position]) {
                return false;
            }

            $candidates[] = $route;
        }

        return $candidates;
    }

    /**
     * Index every route after the leading routes by the literal path prefix its compiled pattern requires.
     *
     * A route is filed under a "/" delimited prefix that every path it can match must contain. Routes
     * whose pattern does not have that shape are kept as candidates for every request. Routes not yet
     * compiled are compiled here. Returns false when the index must not be used for the routes.
     *
     * @param  array<array-key, \Illuminate\Routing\Route>  $routes
     * @return array{leading: array<array-key, \Illuminate\Routing\Route>, routes: list<\Illuminate\Routing\Route>, compiled: list<\Symfony\Component\Routing\CompiledRoute>, regexes: list<string>, prefixes: list<string>, exact: array<string, int|list<int>>, paths: array<string, int|list<int>>, always: list<int>}|false
     */
    private function buildRouteIndex(array $routes): array|false
    {
        // Small collections are matched faster by a plain scan.
        if (count($routes) < 64) {
            return false;
        }

        foreach ($routes as $route) {
            if ($route::class !== Route::class) {
                return false;
            }
        }

        $index = [
            'leading' => array_slice($routes, 0, 16, true),
            'routes' => array_values(array_slice($routes, 16, null, true)),
            'compiled' => [],
            'regexes' => [],
            'prefixes' => [],
            'exact' => [],
            'paths' => [],
            'always' => [],
        ];

        foreach ($index['routes'] as $position => $route) {
            if (! $route->compiled) {
                // A route that cannot compile keeps throwing where a full scan reaches it.
                try {
                    $route->compiled = $route->toSymfonyRoute()->compile();
                } catch (\Throwable) {
                    return false;
                }
            }

            $compiled = $route->compiled;

            if (! $compiled instanceof CompiledRoute || $compiled::class !== CompiledRoute::class) {
                return false;
            }

            try {
                $index['regexes'][$position] = $compiled->getRegex();
                $index['prefixes'][$position] = $compiled->getStaticPrefix();
            } catch (\Error) {
                return false;
            }

            $index['compiled'][$position] = $compiled;
        }

        foreach ($index['routes'] as $position => $route) {
            [$bucket, $key] = $this->routeIndexKey($index['prefixes'][$position], $index['regexes'][$position]);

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
     * Determine the index bucket and path prefix for a compiled route pattern.
     *
     * @return array{'exact'|'paths'|'always', string}
     */
    private function routeIndexKey(string $prefix, string $regex): array
    {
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
