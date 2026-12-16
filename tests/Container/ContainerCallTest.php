<?php

namespace Illuminate\Tests\Container;

use Closure;
use Error;
use Illuminate\Container\Container;
use Illuminate\Contracts\Container\BindingResolutionException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;

use function func_get_args;

class ContainerCallTest extends TestCase
{
    public function testCallWithAtSignBasedClassReferencesWithoutMethodThrowsException()
    {
        $this->expectException(Error::class);
        $this->expectExceptionMessage('Call to undefined function ContainerTestCallStub()');

        $container = new Container;
        $container->call('ContainerTestCallStub');
    }

    public function testCallWithAtSignBasedClassReferences()
    {
        $container = new Container;
        $result = $container->call(ContainerTestCallStub::class.'@work', ['foo', 'bar']);
        $this->assertEquals(['foo', 'bar'], $result);

        $container = new Container;
        $result = $container->call(ContainerTestCallStub::class.'@inject');
        $this->assertInstanceOf(ContainerCallConcreteStub::class, $result[0]);
        $this->assertSame('taylor', $result[1]);

        $container = new Container;
        $result = $container->call(ContainerTestCallStub::class.'@inject', ['default' => 'foo']);
        $this->assertInstanceOf(ContainerCallConcreteStub::class, $result[0]);
        $this->assertSame('foo', $result[1]);

        $container = new Container;
        $result = $container->call(ContainerTestCallStub::class, ['foo', 'bar'], 'work');
        $this->assertEquals(['foo', 'bar'], $result);
    }

    public function testCallWithCallableArray()
    {
        $container = new Container;
        $stub = new ContainerTestCallStub;
        $result = $container->call([$stub, 'work'], ['foo', 'bar']);
        $this->assertEquals(['foo', 'bar'], $result);
    }

    public function testCallWithStaticMethodNameString()
    {
        $container = new Container;
        $result = $container->call(ContainerStaticMethodStub::class.'::inject');
        $this->assertInstanceOf(ContainerCallConcreteStub::class, $result[0]);
        $this->assertSame('taylor', $result[1]);
    }

    public function testCallWithGlobalMethodName()
    {
        $container = new Container;
        $result = $container->call('Illuminate\Tests\Container\containerTestInject');
        $this->assertInstanceOf(ContainerCallConcreteStub::class, $result[0]);
        $this->assertSame('taylor', $result[1]);
    }

    public function testCallWithBoundMethod()
    {
        $container = new Container;
        $container->bindMethod(ContainerTestCallStub::class.'@unresolvable', function ($stub) {
            return $stub->unresolvable('foo', 'bar');
        });
        $result = $container->call(ContainerTestCallStub::class.'@unresolvable');
        $this->assertEquals(['foo', 'bar'], $result);

        $container = new Container;
        $container->bindMethod(ContainerTestCallStub::class.'@unresolvable', function ($stub) {
            return $stub->unresolvable('foo', 'bar');
        });
        $result = $container->call([new ContainerTestCallStub, 'unresolvable']);
        $this->assertEquals(['foo', 'bar'], $result);

        $container = new Container;
        $result = $container->call([new ContainerTestCallStub, 'inject'], ['_stub' => 'foo', 'default' => 'bar']);
        $this->assertInstanceOf(ContainerCallConcreteStub::class, $result[0]);
        $this->assertSame('bar', $result[1]);

        $container = new Container;
        $result = $container->call([new ContainerTestCallStub, 'inject'], ['_stub' => 'foo']);
        $this->assertInstanceOf(ContainerCallConcreteStub::class, $result[0]);
        $this->assertSame('taylor', $result[1]);
    }

    public function testBindMethodAcceptsAnArray()
    {
        $container = new Container;
        $container->bindMethod([ContainerTestCallStub::class, 'unresolvable'], function ($stub) {
            return $stub->unresolvable('foo', 'bar');
        });
        $result = $container->call(ContainerTestCallStub::class.'@unresolvable');
        $this->assertEquals(['foo', 'bar'], $result);

        $container = new Container;
        $container->bindMethod([ContainerTestCallStub::class, 'unresolvable'], function ($stub) {
            return $stub->unresolvable('foo', 'bar');
        });
        $result = $container->call([new ContainerTestCallStub, 'unresolvable']);
        $this->assertEquals(['foo', 'bar'], $result);
    }

    public function testClosureCallWithInjectedDependency()
    {
        $container = new Container;
        $resolved = $container->call(function (ContainerCallConcreteStub $stub) {
            return $stub;
        }, ['foo' => 'bar']);

        $this->assertInstanceOf(ContainerCallConcreteStub::class, $resolved);

        $given = new ContainerCallConcreteStub;
        $resolved = $container->call(function (ContainerCallConcreteStub $stub) {
            return $stub;
        }, ['foo' => 'bar', 'stub' => $given]);

        $this->assertSame($given, $resolved);
    }

    public function testCallWithDependencies()
    {
        $container = new Container;
        $result = $container->call(function (stdClass $foo, $bar = []) {
            return func_get_args();
        });

        $this->assertInstanceOf(stdClass::class, $result[0]);
        $this->assertSame([], $result[1]);

        $result = $container->call(function (stdClass $foo, $bar = []) {
            return func_get_args();
        }, ['bar' => 'taylor']);

        $this->assertInstanceOf(stdClass::class, $result[0]);
        $this->assertSame('taylor', $result[1]);

        $stub = new ContainerCallConcreteStub;
        $result = $container->call(function (stdClass $foo, ContainerCallConcreteStub $bar) {
            return func_get_args();
        }, [ContainerCallConcreteStub::class => $stub]);

        $this->assertInstanceOf(stdClass::class, $result[0]);
        $this->assertSame($stub, $result[1]);

        // Wrap a function...
        $result = $container->wrap(function (stdClass $foo, $bar = []) {
            return func_get_args();
        }, ['bar' => 'taylor']);

        $this->assertInstanceOf(Closure::class, $result);
        $result = $result();

        $this->assertInstanceOf(stdClass::class, $result[0]);
        $this->assertSame('taylor', $result[1]);
    }

    public function testCallWithVariadicDependency()
    {
        $stub1 = new ContainerCallConcreteStub;
        $stub2 = new ContainerCallConcreteStub;

        $container = new Container;
        $container->bind(ContainerCallConcreteStub::class, function () use ($stub1, $stub2): array {
            return [
                $stub1,
                $stub2,
            ];
        });

        $result = $container->call(function (stdClass $foo, ContainerCallConcreteStub ...$bar) {
            return func_get_args();
        });

        $this->assertInstanceOf(stdClass::class, $result[0]);
        $this->assertInstanceOf(ContainerCallConcreteStub::class, $result[1]);
        $this->assertSame($stub1, $result[1]);
        $this->assertSame($stub2, $result[2]);
    }

    public function testCallWithCallableObject()
    {
        $container = new Container;
        $callable = new ContainerCallCallableStub;
        $result = $container->call($callable);
        $this->assertInstanceOf(ContainerCallConcreteStub::class, $result[0]);
        $this->assertSame('jeffrey', $result[1]);
    }

    public function testCallWithCallableClassString()
    {
        $container = new Container;
        $result = $container->call(ContainerCallCallableClassStringStub::class);
        $this->assertInstanceOf(ContainerCallConcreteStub::class, $result[0]);
        $this->assertSame('jeffrey', $result[1]);
        $this->assertInstanceOf(ContainerTestCallStub::class, $result[2]);
    }

    public function testCallWithoutRequiredParamsThrowsException()
    {
        $this->expectExceptionObject(new BindingResolutionException('Unable to resolve dependency [Parameter #0 [ <required> $foo ]] in class Illuminate\Tests\Container\ContainerTestCallStub'));

        $container = new Container;
        $container->call(ContainerTestCallStub::class.'@unresolvable');
    }

    public function testCallWithUnnamedParametersThrowsException()
    {
        $this->expectExceptionObject(new BindingResolutionException('Unable to resolve dependency [Parameter #0 [ <required> $foo ]] in class Illuminate\Tests\Container\ContainerTestCallStub'));

        $container = new Container;
        $container->call([new ContainerTestCallStub, 'unresolvable'], ['foo', 'bar']);
    }

    public function testCallWithoutRequiredParamsOnClosureThrowsException()
    {
        $this->expectExceptionObject(new BindingResolutionException('Unable to resolve dependency [Parameter #0 [ <required> $foo ]] in class Illuminate\Tests\Container\ContainerCallTest'));

        $container = new Container;
        $container->call(function ($foo, $bar = 'default') {
            return $foo;
        });
    }

    public function testCallCleansUpBuildStackAfterException()
    {
        $container = new Container;

        $container->when(ContainerCallFailingStub::class)
            ->needs(ContainerCallConcreteStub::class)
            ->give(ContainerCallContextualConcreteStub::class);

        try {
            $container->call([new ContainerCallFailingStub, 'handle']);

            $this->fail('Expected the callback to throw an exception.');
        } catch (RuntimeException) {
            // Expected.
        }

        $dependency = $container->make(ContainerCallConcreteStub::class);

        $this->assertInstanceOf(ContainerCallConcreteStub::class, $dependency);
        $this->assertNotInstanceOf(ContainerCallContextualConcreteStub::class, $dependency);
    }

    public function testCallWithNullableClassParameterDefaultValue()
    {
        $container = new Container;

        $result = $container->call(function (?ContainerCallConcreteStub $stub = null) {
            return $stub;
        });

        $this->assertNull($result);
    }

    public function testCallWithNullableClassParameterDefaultValueWithBinding()
    {
        $container = new Container;
        $container->bind(ContainerCallConcreteStub::class);

        $result = $container->call(function (?ContainerCallConcreteStub $stub = null) {
            return $stub;
        });

        $this->assertInstanceOf(ContainerCallConcreteStub::class, $result);
    }

    public function testRepeatedCallsResolveDependenciesAgainEachTime()
    {
        $container = new Container;
        $instance = new ContainerCallRepeatedStub;

        $first = $container->call([$instance, 'inject']);
        $second = $container->call([$instance, 'inject']);

        $this->assertInstanceOf(ContainerCallConcreteStub::class, $first[0]);
        $this->assertNotSame($first[0], $second[0]);
        $this->assertSame('taylor', $second[1]);

        $container->instance(ContainerCallConcreteStub::class, $shared = new ContainerCallConcreteStub);

        $this->assertSame($shared, $container->call([$instance, 'inject'])[0]);
        $this->assertSame([], $container->call([$instance, 'nothing']));
        $this->assertSame(['extra'], $container->call([$instance, 'nothing'], ['unknown' => 'extra']));
    }

    public function testRepeatedCallsHonorNamedAndClassKeyedParameters()
    {
        $container = new Container;
        $instance = new ContainerCallRepeatedStub;
        $given = new ContainerCallConcreteStub;

        for ($i = 0; $i < 2; $i++) {
            $this->assertSame([$given, 'named'], $container->call([$instance, 'inject'], ['stub' => $given, 'default' => 'named']));
            $this->assertSame([$given, 'taylor'], $container->call([$instance, 'inject'], [ContainerCallConcreteStub::class => $given]));
            $this->assertSame([$given, 'taylor', 'trailing'], $container->call([$instance, 'inject'], ['stub' => $given, 'trailing']));
            $this->assertNotSame($given, $container->call([$instance, 'inject'])[0]);
        }
    }

    public function testMethodBindingRegisteredAfterAMethodWasCalledIsUsed()
    {
        $container = new Container;
        $instance = new ContainerCallRepeatedStub;

        $this->assertSame([], $container->call([$instance, 'nothing']));
        $this->assertCount(2, $container->call([$instance, 'inject']));

        $container->bindMethod(ContainerCallRepeatedStub::class.'@nothing', fn ($stub) => 'bound nothing');
        $container->bindMethod([ContainerCallRepeatedStub::class, 'inject'], fn ($stub, $container) => [$stub, $container]);

        $this->assertSame('bound nothing', $container->call([$instance, 'nothing']));
        $this->assertSame([$instance, $container], $container->call([$instance, 'inject']));
        $this->assertSame([], (new Container)->call([$instance, 'nothing']));
    }

    public function testRepeatedCallsDoNotShareDefaultValuesOrPlansBetweenObjectsOfDifferentClasses()
    {
        $container = new Container;

        $this->assertSame('parent', $container->call([new ContainerCallRepeatedStub, 'name']));
        $this->assertSame('child', $container->call([new ContainerCallRepeatedChildStub, 'name']));
        $this->assertSame('parent', $container->call([new ContainerCallRepeatedStub, 'name']));
        $this->assertSame('child given', $container->call([new ContainerCallRepeatedChildStub, 'name'], ['suffix' => ' given']));

        $first = $container->call([new ContainerCallRepeatedStub, 'fresh']);
        $second = $container->call([new ContainerCallRepeatedStub, 'fresh']);

        $this->assertNotSame($first, $second);
    }

    public function testRepeatedCallsKeepContextualBindingsOfTheCalledClass()
    {
        $container = new Container;
        $instance = new ContainerCallRepeatedStub;

        $this->assertNotInstanceOf(ContainerCallContextualConcreteStub::class, $container->call([$instance, 'inject'])[0]);

        $container->when(ContainerCallRepeatedStub::class)
            ->needs(ContainerCallConcreteStub::class)
            ->give(ContainerCallContextualConcreteStub::class);

        $this->assertInstanceOf(ContainerCallContextualConcreteStub::class, $container->call([$instance, 'inject'])[0]);
        $this->assertInstanceOf(ContainerCallContextualConcreteStub::class, $container->call([$instance, 'inject'])[0]);
        $this->assertNotInstanceOf(ContainerCallContextualConcreteStub::class, $container->make(ContainerCallConcreteStub::class));
    }

    public function testRepeatedCallsStillReportUnresolvableParameters()
    {
        $container = new Container;
        $instance = new ContainerCallRepeatedStub;

        for ($i = 0; $i < 2; $i++) {
            try {
                $container->call([$instance, 'required']);

                $this->fail('Expected a binding resolution exception.');
            } catch (BindingResolutionException $e) {
                $this->assertStringContainsString('Unable to resolve dependency [Parameter #0 [ <required> $value ]]', $e->getMessage());
            }
        }

        $this->assertSame('given', $container->call([$instance, 'required'], ['value' => 'given']));
        $this->assertNull($container->call([$instance, 'required'], ['value' => null]));
    }
}

class ContainerTestCallStub
{
    public function work(): array
    {
        return func_get_args();
    }

    public function inject(ContainerCallConcreteStub $stub, $default = 'taylor'): array
    {
        return func_get_args();
    }

    public function unresolvable($foo, $bar): array
    {
        return func_get_args();
    }
}

class ContainerCallConcreteStub
{
    //
}

class ContainerCallContextualConcreteStub extends ContainerCallConcreteStub
{
    //
}

class ContainerCallFailingStub
{
    public function handle(ContainerCallConcreteStub $stub): never
    {
        throw new RuntimeException('Expected.');
    }
}

function containerTestInject(ContainerCallConcreteStub $stub, $default = 'taylor')
{
    return func_get_args();
}

class ContainerStaticMethodStub
{
    public static function inject(ContainerCallConcreteStub $stub, $default = 'taylor'): array
    {
        return func_get_args();
    }
}

class ContainerCallCallableStub
{
    public function __invoke(ContainerCallConcreteStub $stub, $default = 'jeffrey'): array
    {
        return func_get_args();
    }
}

class ContainerCallCallableClassStringStub
{
    public $stub;

    public $default;

    public function __construct(ContainerCallConcreteStub $stub, $default = 'jeffrey')
    {
        $this->stub = $stub;
        $this->default = $default;
    }

    public function __invoke(ContainerTestCallStub $dependency): array
    {
        return [$this->stub, $this->default, $dependency];
    }
}

class ContainerCallRepeatedStub
{
    public function nothing()
    {
        return func_get_args();
    }

    public function inject(ContainerCallConcreteStub $stub, $default = 'taylor')
    {
        return func_get_args();
    }

    public function name($suffix = '')
    {
        return 'parent'.$suffix;
    }

    public function fresh(stdClass $value = new stdClass)
    {
        return $value;
    }

    public function required($value)
    {
        return $value;
    }
}

class ContainerCallRepeatedChildStub extends ContainerCallRepeatedStub
{
    public function name($suffix = '')
    {
        return 'child'.$suffix;
    }
}
