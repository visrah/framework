<?php

namespace Illuminate\Tests\Container;

use Illuminate\Container\Container;
use LogicException;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionNamedType;

use function array_slice;

class ContainerResolutionShortcutsTest extends TestCase
{
    public function testUnrelatedContextualBindingDoesNotChangeSingletonResolution()
    {
        $container = new Container;
        $container->singleton(ShortcutContractStub::class, ShortcutImplementationStub::class);
        $shared = $container->make(ShortcutContractStub::class);

        $container->when(ShortcutUnrelatedConsumerStub::class)->needs('$value')->give('contextual');

        $this->assertSame($shared, $container->make(ShortcutContractStub::class));
        $this->assertSame($shared, $container->make(ShortcutConsumerStub::class)->dependency);
        $this->assertSame($shared, $container->make(ShortcutConsumerStub::class)->dependency);
        $this->assertSame('contextual', $container->make(ShortcutUnrelatedConsumerStub::class)->value);
    }

    public function testContextualBindingStillReplacesSharedDependencyForItsConsumerOnly()
    {
        $container = new Container;
        $container->singleton(ShortcutContractStub::class, ShortcutImplementationStub::class);
        $shared = $container->make(ShortcutContractStub::class);

        // Warm the constructor plans before the contextual binding exists.
        $container->make(ShortcutConsumerStub::class);
        $container->make(ShortcutOtherConsumerStub::class);

        $container->when(ShortcutOtherConsumerStub::class)
            ->needs(ShortcutContractStub::class)
            ->give(ShortcutAlternativeStub::class);

        $this->assertSame($shared, $container->make(ShortcutConsumerStub::class)->dependency);
        $this->assertInstanceOf(ShortcutAlternativeStub::class, $container->make(ShortcutOtherConsumerStub::class)->dependency);

        $nested = $container->make(ShortcutNestedConsumerStub::class);

        $this->assertSame($shared, $nested->first->dependency);
        $this->assertInstanceOf(ShortcutAlternativeStub::class, $nested->second->dependency);
        $this->assertSame($shared, $container->make(ShortcutContractStub::class));
    }

    public function testContextualBindingAppliesToAutowiredAndPlainDependenciesAfterTheyWereWarmed()
    {
        $container = new Container;

        $container->make(ShortcutPlainStub::class);
        $container->make(ShortcutAutowiredStub::class);
        $container->make(ShortcutAutowiredStub::class);
        $container->make(ShortcutWrapperStub::class);

        $container->when(ShortcutWrapperStub::class)->needs(ShortcutPlainStub::class)->give(ShortcutPlainChildStub::class);
        $container->when(ShortcutWrapperStub::class)->needs(ShortcutAutowiredStub::class)->give(function () {
            return new ShortcutAutowiredStub(new ShortcutPlainChildStub);
        });

        $wrapper = $container->make(ShortcutWrapperStub::class);

        $this->assertInstanceOf(ShortcutPlainChildStub::class, $wrapper->plain);
        $this->assertInstanceOf(ShortcutPlainChildStub::class, $wrapper->autowired->plain);
        $this->assertNotInstanceOf(ShortcutPlainChildStub::class, $container->make(ShortcutPlainStub::class));
        $this->assertNotInstanceOf(ShortcutPlainChildStub::class, $container->make(ShortcutAutowiredStub::class)->plain);
    }

    public function testWarmedAutowiredClassHonorsLaterBindingsExtendersAndInstances()
    {
        $container = new Container;

        $first = $container->make(ShortcutAutowiredStub::class);
        $second = $container->make(ShortcutAutowiredStub::class);

        $this->assertNotSame($first, $second);
        $this->assertTrue($container->resolved(ShortcutAutowiredStub::class));
        $this->assertFalse($container->isShared(ShortcutAutowiredStub::class));

        $container->bind(ShortcutPlainStub::class, ShortcutPlainChildStub::class);
        $this->assertInstanceOf(ShortcutPlainChildStub::class, $container->make(ShortcutAutowiredStub::class)->plain);

        $container->extend(ShortcutAutowiredStub::class, function ($instance) {
            $instance->extended = true;

            return $instance;
        });
        $this->assertTrue($container->make(ShortcutAutowiredStub::class)->extended);

        $container->instance(ShortcutAutowiredStub::class, $instance = new ShortcutAutowiredStub(new ShortcutPlainStub));
        $this->assertSame($instance, $container->make(ShortcutAutowiredStub::class));
    }

    public function testWarmedAutowiredClassFiresRebindingCallbacksWhenBoundLater()
    {
        $container = new Container;
        $container->make(ShortcutAutowiredStub::class);
        $container->make(ShortcutAutowiredStub::class);

        $rebound = [];
        $container->rebinding(ShortcutAutowiredStub::class, function ($container, $instance) use (&$rebound) {
            $rebound[] = $instance;
        });

        $container->bind(ShortcutAutowiredStub::class, fn () => 'replacement');

        $this->assertSame(['replacement'], $rebound);
    }

    public function testWarmedAutowiredDependencyDoesNotInheritParameterOverrides()
    {
        $container = new Container;
        $container->make(ShortcutNamedParameterStub::class);
        $container->make(ShortcutNamedParameterOwnerStub::class);

        $owner = $container->make(ShortcutNamedParameterOwnerStub::class, ['value' => 'overridden']);

        $this->assertSame('overridden', $owner->value);
        $this->assertSame('default', $owner->inner->value);
    }

    public function testHooksRegisteredAfterAnAutowiredClassWasWarmedStillFire()
    {
        $container = new Container;
        $container->make(ShortcutAutowiredStub::class);
        $container->make(ShortcutAutowiredStub::class);

        $fired = [];
        $container->beforeResolving(ShortcutAutowiredStub::class, function () use (&$fired) {
            $fired[] = 'before';
        });
        $container->resolving(ShortcutAutowiredStub::class, function () use (&$fired) {
            $fired[] = 'resolving';
        });
        $container->afterResolving(ShortcutPlainStub::class, function () use (&$fired) {
            $fired[] = 'after plain';
        });

        $container->make(ShortcutAutowiredStub::class);

        $this->assertSame(['before', 'after plain', 'resolving'], $fired);
    }

    public function testResolvingCallbackMatchesAreForgottenWhenCallbacksAreRegistered()
    {
        $container = new Container;
        $container->bind('shortcut', fn () => new ShortcutPlainChildStub);

        $fired = [];
        $container->resolving(ShortcutPlainStub::class, function () use (&$fired) {
            $fired[] = 'parent';
        });

        $container->make('shortcut');
        $container->make('shortcut');

        $container->resolving(ShortcutPlainChildStub::class, function () use (&$fired) {
            $fired[] = 'child';
        });
        $container->afterResolving('shortcut', function () use (&$fired) {
            $fired[] = 'abstract';
        });

        $container->make('shortcut');

        $this->assertSame(['parent', 'parent', 'parent', 'child', 'abstract'], $fired);
    }

    public function testCallbacksRegisteredWhileCallbacksFireAreUsedByTheSameResolution()
    {
        $container = new Container;
        $container->bind('shortcut', fn () => new ShortcutPlainStub);

        $fired = [];
        $registered = false;
        $container->resolving(ShortcutPlainStub::class, function ($instance, $container) use (&$fired, &$registered) {
            $fired[] = 'resolving';

            if (! $registered) {
                $registered = true;

                $container->afterResolving(ShortcutPlainStub::class, function () use (&$fired) {
                    $fired[] = 'after';
                });
            }
        });

        $container->make('shortcut');
        $container->make('shortcut');

        $this->assertSame(['resolving', 'after', 'resolving', 'after'], $fired);
    }

    public function testRememberedCallbackMatchesNoticeTypesThatBecomeAliases()
    {
        $container = new Container;
        $container->bind('shortcut', fn () => new ShortcutAliasTargetStub);

        $fired = 0;
        $container->afterResolving(__NAMESPACE__.'\ShortcutLateAliasStub', function () use (&$fired) {
            $fired++;
        });

        $container->make('shortcut');
        $container->make('shortcut');
        $this->assertSame(0, $fired);

        class_alias(ShortcutAliasTargetStub::class, __NAMESPACE__.'\ShortcutLateAliasStub');

        $container->make('shortcut');
        $this->assertSame(1, $fired);
    }

    public function testClonesDoNotShareRememberedCallbackMatches()
    {
        $container = new Container;
        $container->bind('shortcut', fn () => new ShortcutPlainStub);

        $fired = [];
        $container->resolving(ShortcutPlainStub::class, function () use (&$fired) {
            $fired[] = 'original';
        });
        $container->make('shortcut');

        $clone = clone $container;
        $clone->resolving(ShortcutPlainStub::class, function () use (&$fired) {
            $fired[] = 'clone';
        });

        $container->make('shortcut');
        $clone->make('shortcut');

        $this->assertSame(['original', 'original', 'original', 'clone'], $fired);
    }

    public function testAliasChainsAndCyclesResolveLikeGetAlias()
    {
        $container = new Container;
        $container->instance('shortcut.target', $target = new ShortcutPlainStub);
        $container->alias('shortcut.target', 'shortcut.first');
        $container->alias('shortcut.first', 'shortcut.second');

        $this->assertSame($target, $container->make('shortcut.first'));
        $this->assertSame($target, $container->make('shortcut.second'));

        $container->alias('shortcut.b', 'shortcut.a');
        $container->alias('shortcut.a', 'shortcut.b');

        try {
            $container->make('shortcut.a');

            $this->fail('Expected a circular alias exception.');
        } catch (LogicException $e) {
            $this->assertSame('Circular alias reference for [shortcut.a].', $e->getMessage());
        }
    }

    public function testSubclassWithoutOverridesResolvesLikeTheContainer()
    {
        $container = new ShortcutPlainSubclassContainer;
        $container->singleton(ShortcutContractStub::class, ShortcutImplementationStub::class);

        $this->assertSame(1, Container::detectStockResolutionMode(ShortcutPlainSubclassContainer::class));
        $this->assertSame(
            $container->make(ShortcutConsumerStub::class)->dependency,
            $container->make(ShortcutConsumerStub::class)->dependency
        );
        $this->assertNotSame($container->make(ShortcutAutowiredStub::class), $container->make(ShortcutAutowiredStub::class));
    }

    public function testSubclassOverridingAContainerMethodSeesEveryResolution()
    {
        $container = new ShortcutRecordingContainer;
        $container->singleton(ShortcutContractStub::class, ShortcutImplementationStub::class);

        $this->assertSame(0, Container::detectStockResolutionMode(ShortcutRecordingContainer::class));

        $container->make(ShortcutConsumerStub::class);
        $container->made = [];
        $container->make(ShortcutConsumerStub::class);
        $container->make(ShortcutPlainStub::class);

        $this->assertSame([
            ShortcutConsumerStub::class,
            ShortcutContractStub::class,
            ShortcutPlainStub::class,
        ], $container->made);
    }

    public function testSubclassOverridingAliasLookupIsNotStock()
    {
        $this->assertSame(0, Container::detectStockResolutionMode(ShortcutProtectedOverrideContainer::class));

        $container = new ShortcutProtectedOverrideContainer;
        $container->singleton(ShortcutContractStub::class, ShortcutImplementationStub::class);
        $container->make(ShortcutContractStub::class);
        $container->make(ShortcutContractStub::class);

        $this->assertGreaterThanOrEqual(2, $container->aliasLookups);
    }

    public function testConstructorPlansAndPlainClassesSurviveCacheOverflow()
    {
        $container = new Container;

        for ($i = 0; $i < 1100; $i++) {
            $plain = "ShortcutOverflowPlain{$i}";
            $autowired = "ShortcutOverflowAutowired{$i}";

            if (! class_exists(__NAMESPACE__.'\\'.$plain, false)) {
                eval('namespace '.__NAMESPACE__."; class {$plain} {} class {$autowired} { public function __construct(public {$plain} \$plain) {} }");
            }

            $this->assertInstanceOf(__NAMESPACE__.'\\'.$plain, $container->make(__NAMESPACE__.'\\'.$autowired)->plain);
        }

        for ($i = 0; $i < 1100; $i += 100) {
            $this->assertInstanceOf(
                __NAMESPACE__."\\ShortcutOverflowPlain{$i}",
                $container->make(__NAMESPACE__."\\ShortcutOverflowAutowired{$i}")->plain
            );
            $this->assertInstanceOf(
                __NAMESPACE__."\\ShortcutOverflowPlain{$i}",
                $container->make(__NAMESPACE__."\\ShortcutOverflowPlain{$i}")
            );
        }

        $this->assertNotSame($container->make(ShortcutAutowiredStub::class), $container->make(ShortcutAutowiredStub::class));
    }

    public function testStockMiddlewareDependencyTableMatchesTheRealConstructors()
    {
        $table = (new ReflectionClass(Container::class))->getConstant('STOCK_MIDDLEWARE_DEPENDENCIES');

        $this->assertNotEmpty($table);

        foreach ($table as $middleware => $dependencies) {
            $this->assertTrue(class_exists($middleware), "[{$middleware}] does not exist.");

            $reflection = new ReflectionClass($middleware);
            $constructor = $reflection->getConstructor();

            $this->assertSame([], $reflection->getAttributes(), "[{$middleware}] has class attributes.");
            $this->assertNotNull($constructor, "[{$middleware}] has no constructor.");
            $this->assertSame($middleware, $constructor->class, "[{$middleware}] inherits its constructor.");

            $types = [];

            foreach ($constructor->getParameters() as $parameter) {
                $type = $parameter->getType();

                $this->assertInstanceOf(ReflectionNamedType::class, $type, "[{$middleware}] has an untyped constructor parameter.");
                $this->assertFalse($type->isBuiltin(), "[{$middleware}] has a primitive constructor parameter.");
                $this->assertFalse($parameter->isDefaultValueAvailable(), "[{$middleware}] has an optional constructor parameter.");
                $this->assertFalse($parameter->isVariadic(), "[{$middleware}] has a variadic constructor parameter.");
                $this->assertSame([], $parameter->getAttributes(), "[{$middleware}] has a constructor parameter attribute.");

                $types[] = $type->getName();
            }

            $this->assertSame($dependencies, $types, "[{$middleware}] constructor dependencies changed.");

            // The constructor may only store what it is given: each statement
            // assigns a parameter to a property, or the parameters are promoted.
            $lines = array_slice(file($reflection->getFileName()), $constructor->getStartLine() - 1, $constructor->getEndLine() - $constructor->getStartLine() + 1);
            $body = implode('', $lines);
            $body = trim(substr($body, strpos($body, '{') + 1, strrpos($body, '}') - strpos($body, '{') - 1));

            foreach (array_filter(array_map('trim', explode(';', $body))) as $statement) {
                // Delegating to a parent constructor is fine when the parent is
                // itself a table entry, since it is then held to the same rule.
                if (str_starts_with($statement, 'parent::__construct(')) {
                    $this->assertArrayHasKey($reflection->getParentClass()->getName(), $table);

                    continue;
                }

                $this->assertMatchesRegularExpression(
                    '/^\$this->\w+ = \$\w+$/', $statement, "[{$middleware}] constructor does more than assign its dependencies."
                );
            }
        }
    }
}

interface ShortcutContractStub
{
    //
}

class ShortcutImplementationStub implements ShortcutContractStub
{
    //
}

class ShortcutAlternativeStub implements ShortcutContractStub
{
    //
}

class ShortcutConsumerStub
{
    public function __construct(public ShortcutContractStub $dependency)
    {
        //
    }
}

class ShortcutOtherConsumerStub
{
    public function __construct(public ShortcutContractStub $dependency)
    {
        //
    }
}

class ShortcutNestedConsumerStub
{
    public function __construct(public ShortcutConsumerStub $first, public ShortcutOtherConsumerStub $second)
    {
        //
    }
}

class ShortcutUnrelatedConsumerStub
{
    public function __construct(public $value = 'default')
    {
        //
    }
}

class ShortcutPlainStub
{
    //
}

class ShortcutPlainChildStub extends ShortcutPlainStub
{
    //
}

class ShortcutAliasTargetStub
{
    //
}

class ShortcutAutowiredStub
{
    public $extended = false;

    public function __construct(public ShortcutPlainStub $plain)
    {
        //
    }
}

class ShortcutWrapperStub
{
    public function __construct(public ShortcutPlainStub $plain, public ShortcutAutowiredStub $autowired)
    {
        //
    }
}

class ShortcutNamedParameterStub
{
    public function __construct(public ShortcutPlainStub $plain, public $value = 'default')
    {
        //
    }
}

class ShortcutNamedParameterOwnerStub
{
    public function __construct(public ShortcutNamedParameterStub $inner, public $value = 'default')
    {
        //
    }
}

class ShortcutPlainSubclassContainer extends Container
{
    public function helper()
    {
        return 'helper';
    }
}

class ShortcutRecordingContainer extends Container
{
    public $made = [];

    public function make($abstract, array $parameters = [])
    {
        $this->made[] = $abstract;

        return parent::make($abstract, $parameters);
    }
}

class ShortcutProtectedOverrideContainer extends Container
{
    public $aliasLookups = 0;

    public function getAlias($abstract)
    {
        if ($abstract === ShortcutContractStub::class) {
            $this->aliasLookups++;
        }

        return parent::getAlias($abstract);
    }
}
