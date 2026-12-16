<?php

namespace Illuminate\Tests\Routing;

use Attribute;
use Illuminate\Container\Container;
use Illuminate\Contracts\Container\ContextualAttribute;
use Illuminate\Routing\ControllerDispatcher;
use Illuminate\Routing\Route;
use PHPUnit\Framework\TestCase;

class ControllerDispatcherDependenciesTest extends TestCase
{
    public function testDependenciesAreResolvedFreshOnEveryDispatch()
    {
        $container = new Container;
        $dispatcher = new ControllerDispatcher($container);
        $controller = new DispatcherDependenciesController;

        $results = [];

        foreach ([1, 2] as $pass) {
            $route = new Route('GET', 'items/{id}', ['uses' => DispatcherDependenciesController::class.'@show']);
            $route->parameters = ['id' => '5'];

            $results[] = $dispatcher->dispatch($route, $controller, 'show');
        }

        [$first, $second] = $results;

        $this->assertInstanceOf(DispatcherDependenciesService::class, $first[0]);
        $this->assertSame('5', $first[1]);
        $this->assertNotSame($first[2], $second[2], 'Default objects must be created on each call.');
        $this->assertSame(DispatcherDependenciesSuit::Hearts, $first[3]);
        $this->assertSame('contextual:value', $first[4]);
        $this->assertSame(10, $first[5]);
        $this->assertSame(4, DispatcherDependenciesAttribute::$made, 'The attribute is built to resolve and again for its after callbacks.');
    }

    public function testParametersAlreadyBoundAreNotResolvedAgain()
    {
        $container = new Container;
        $dispatcher = new ControllerDispatcher($container);
        $service = new DispatcherDependenciesService;

        foreach ([1, 2] as $pass) {
            $route = new Route('GET', 'items/{service}', ['uses' => DispatcherDependenciesController::class.'@bound']);
            $route->parameters = ['service' => $service];

            $this->assertSame([$service], $dispatcher->dispatch($route, new DispatcherDependenciesController, 'bound'));
        }
    }
}

class DispatcherDependenciesService
{
}

enum DispatcherDependenciesSuit: string
{
    case Hearts = 'hearts';
}

#[Attribute(Attribute::TARGET_PARAMETER)]
class DispatcherDependenciesAttribute implements ContextualAttribute
{
    public static int $made = 0;

    public function __construct(public string $value)
    {
        static::$made++;
    }

    public static function resolve(self $attribute, Container $container)
    {
        return 'contextual:'.$attribute->value;
    }
}

class DispatcherDependenciesController
{
    public function show(
        DispatcherDependenciesService $service,
        string $id,
        DispatcherDependenciesService $fallback = new DispatcherDependenciesService,
        DispatcherDependenciesSuit $suit = DispatcherDependenciesSuit::Hearts,
        #[DispatcherDependenciesAttribute('value')] $contextual = null,
        int $limit = 10,
    ) {
        return func_get_args();
    }

    public function bound(DispatcherDependenciesService $service)
    {
        return func_get_args();
    }
}
