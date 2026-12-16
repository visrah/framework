<?php

namespace Illuminate\Tests\Pipeline;

use Closure;
use Exception;
use Illuminate\Container\Container;
use Illuminate\Pipeline\Pipeline;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;
use Throwable;

use function is_string;

class PipelineTest extends TestCase
{
    public function testPipelineBasicUsage()
    {
        $pipeTwo = function ($piped, $next) {
            $_SERVER['__test.pipe.two'] = $piped;

            return $next($piped);
        };

        $result = (new Pipeline(new Container))
            ->send('foo')
            ->through([PipelineTestPipeOne::class, $pipeTwo])
            ->then(function ($piped) {
                return $piped;
            });

        $this->assertSame('foo', $result);
        $this->assertSame('foo', $_SERVER['__test.pipe.one']);
        $this->assertSame('foo', $_SERVER['__test.pipe.two']);

        unset($_SERVER['__test.pipe.one'], $_SERVER['__test.pipe.two']);
    }

    public function testPipelineUsageWithObjects()
    {
        $result = (new Pipeline(new Container))
            ->send('foo')
            ->through([new PipelineTestPipeOne])
            ->then(function ($piped) {
                return $piped;
            });

        $this->assertSame('foo', $result);
        $this->assertSame('foo', $_SERVER['__test.pipe.one']);

        unset($_SERVER['__test.pipe.one']);
    }

    public function testPipelineUsageWithInvokableObjects()
    {
        $result = (new Pipeline(new Container))
            ->send('foo')
            ->through([new PipelineTestPipeTwo])
            ->then(
                function ($piped) {
                    return $piped;
                }
            );

        $this->assertSame('foo', $result);
        $this->assertSame('foo', $_SERVER['__test.pipe.one']);

        unset($_SERVER['__test.pipe.one']);
    }

    public function testPipelineUsageWithCallable()
    {
        $function = function ($piped, $next) {
            $_SERVER['__test.pipe.one'] = 'foo';

            return $next($piped);
        };

        $result = (new Pipeline(new Container))
            ->send('foo')
            ->through([$function])
            ->then(
                function ($piped) {
                    return $piped;
                }
            );

        $this->assertSame('foo', $result);
        $this->assertSame('foo', $_SERVER['__test.pipe.one']);

        unset($_SERVER['__test.pipe.one']);

        $result = (new Pipeline(new Container))
            ->send('bar')
            ->through($function)
            ->thenReturn();

        $this->assertSame('bar', $result);
        $this->assertSame('foo', $_SERVER['__test.pipe.one']);

        unset($_SERVER['__test.pipe.one']);
    }

    public function testPipelineUsageWithPipe()
    {
        $object = new stdClass();

        $object->value = 0;

        $function = function ($object, $next) {
            $object->value++;

            return $next($object);
        };

        $result = (new Pipeline(new Container))
            ->send($object)
            ->through([$function])
            ->pipe([$function])
            ->then(
                function ($piped) {
                    return $piped;
                }
            );

        $this->assertSame($object, $result);
        $this->assertEquals(2, $object->value);
    }

    public function testPipelineThroughMethodOverwritesPreviouslySetAndAppendedPipes()
    {
        $object = new stdClass();

        $object->value = 0;

        $function = function ($object, $next) {
            $object->value++;

            return $next($object);
        };

        $result = (new Pipeline(new Container))
            ->send($object)
            ->through([$function])
            ->pipe([$function])
            ->through([$function])
            ->then(fn ($piped) => $piped);

        $this->assertSame($object, $result);
        $this->assertEquals(1, $object->value);
    }

    public function testPipelineUsageWithInvokableClass()
    {
        $result = (new Pipeline(new Container))
            ->send('foo')
            ->through([PipelineTestPipeTwo::class])
            ->then(
                function ($piped) {
                    return $piped;
                }
            );

        $this->assertSame('foo', $result);
        $this->assertSame('foo', $_SERVER['__test.pipe.one']);

        unset($_SERVER['__test.pipe.one']);
    }

    public function testThenMethodIsNotCalledIfThePipeReturns()
    {
        $_SERVER['__test.pipe.then'] = '(*_*)';
        $_SERVER['__test.pipe.second'] = '(*_*)';

        $result = (new Pipeline(new Container))
            ->send('foo')
            ->through([
                fn ($value, $next): string => 'm(-_-)m',
                fn ($value, $next) => $_SERVER['__test.pipe.second'] = 'm(-_-)m',
            ])
            ->then(function ($piped) {
                $_SERVER['__test.pipe.then'] = '(0_0)';

                return $piped;
            });

        $this->assertSame('m(-_-)m', $result);
        // The then callback is not called.
        $this->assertSame('(*_*)', $_SERVER['__test.pipe.then']);
        // The second pipe is not called.
        $this->assertSame('(*_*)', $_SERVER['__test.pipe.second']);

        unset($_SERVER['__test.pipe.then']);
    }

    public function testThenMethodInputValue()
    {
        $result = (new Pipeline(new Container))
            ->send('foo')
            ->through([function ($value, $next): string {
                $value = $next('::not_foo::');

                $_SERVER['__test.pipe.return'] = $value;

                return 'pipe::'.$value;
            }])
            ->then(function ($piped): string {
                $_SERVER['__test.then.arg'] = $piped;

                return 'then'.$piped;
            });

        $this->assertSame('pipe::then::not_foo::', $result);
        $this->assertSame('::not_foo::', $_SERVER['__test.then.arg']);

        unset($_SERVER['__test.then.arg'], $_SERVER['__test.pipe.return']);
    }

    public function testPipelineUsageWithParameters()
    {
        $parameters = ['one', 'two'];

        $result = (new Pipeline(new Container))
            ->send('foo')
            ->through(PipelineTestParameterPipe::class.':'.implode(',', $parameters))
            ->then(function ($piped) {
                return $piped;
            });

        $this->assertSame('foo', $result);
        $this->assertEquals($parameters, $_SERVER['__test.pipe.parameters']);

        unset($_SERVER['__test.pipe.parameters']);
    }

    public function testPipelineViaChangesTheMethodBeingCalledOnThePipes()
    {
        $pipelineInstance = new Pipeline(new Container);
        $result = $pipelineInstance->send('data')
            ->through(PipelineTestPipeOne::class)
            ->via('differentMethod')
            ->then(function ($piped) {
                return $piped;
            });
        $this->assertSame('data', $result);
    }

    public function testPipelineThrowsExceptionOnResolveWithoutContainer()
    {
        $this->expectExceptionObject(new RuntimeException('A container instance has not been passed to the Pipeline.'));

        (new Pipeline)->send('data')
            ->through(PipelineTestPipeOne::class)
            ->then(function ($piped) {
                return $piped;
            });
    }

    public function testPipelineThrowsExceptionWhenUsingTransactionsWithoutContainer()
    {
        $this->expectExceptionObject(new RuntimeException('A container instance has not been passed to the Pipeline.'));

        (new Pipeline)->send('data')
            ->through(PipelineTestPipeOne::class)
            ->withinTransaction()
            ->then(function ($piped) {
                return $piped;
            });
    }

    public function testPipelineThenReturnMethodRunsPipelineThenReturnsPassable()
    {
        $result = (new Pipeline(new Container))
            ->send('foo')
            ->through([PipelineTestPipeOne::class])
            ->thenReturn();

        $this->assertSame('foo', $result);
        $this->assertSame('foo', $_SERVER['__test.pipe.one']);

        unset($_SERVER['__test.pipe.one']);
    }

    public function testPipelineConditionable()
    {
        $result = (new Pipeline(new Container))
            ->send('foo')
            ->when(true, function (Pipeline $pipeline): void {
                $pipeline->pipe([PipelineTestPipeOne::class]);
            })
            ->then(function ($piped) {
                return $piped;
            });

        $this->assertSame('foo', $result);
        $this->assertSame('foo', $_SERVER['__test.pipe.one']);
        unset($_SERVER['__test.pipe.one']);

        $_SERVER['__test.pipe.one'] = null;
        $result = (new Pipeline(new Container))
            ->send('foo')
            ->when(false, function (Pipeline $pipeline): void {
                $pipeline->pipe([PipelineTestPipeOne::class]);
            })
            ->then(function ($piped) {
                return $piped;
            });

        $this->assertSame('foo', $result);
        $this->assertNull($_SERVER['__test.pipe.one']);
        unset($_SERVER['__test.pipe.one']);
    }

    public function testPipelineFinally()
    {
        $pipeTwo = function ($piped, $next): void {
            $_SERVER['__test.pipe.two'] = $piped;

            $next($piped);
        };

        $result = (new Pipeline(new Container))
            ->send('foo')
            ->through([PipelineTestPipeOne::class, $pipeTwo])
            ->finally(function ($piped): void {
                $_SERVER['__test.pipe.finally'] = $piped;
            })
            ->then(function ($piped) {
                return $piped;
            });

        $this->assertNull($result);
        $this->assertSame('foo', $_SERVER['__test.pipe.one']);
        $this->assertSame('foo', $_SERVER['__test.pipe.two']);
        $this->assertSame('foo', $_SERVER['__test.pipe.finally']);

        unset($_SERVER['__test.pipe.one'], $_SERVER['__test.pipe.two'], $_SERVER['__test.pipe.finally']);
    }

    public function testPipelineFinallyMethodWhenChainIsStopped()
    {
        $pipeTwo = function ($piped): void {
            $_SERVER['__test.pipe.two'] = $piped;
        };

        $result = (new Pipeline(new Container))
            ->send('foo')
            ->through([PipelineTestPipeOne::class, $pipeTwo])
            ->finally(function ($piped): void {
                $_SERVER['__test.pipe.finally'] = $piped;
            })
            ->then(function ($piped) {
                return $piped;
            });

        $this->assertNull($result);
        $this->assertSame('foo', $_SERVER['__test.pipe.one']);
        $this->assertSame('foo', $_SERVER['__test.pipe.two']);
        $this->assertSame('foo', $_SERVER['__test.pipe.finally']);

        unset($_SERVER['__test.pipe.one'], $_SERVER['__test.pipe.two'], $_SERVER['__test.pipe.finally']);
    }

    public function testPipelineFinallyOrder()
    {
        $std = new stdClass();

        $result = (new Pipeline(new Container))
            ->send($std)
            ->through([
                function ($std, $next) {
                    $std->value = 1;

                    return $next($std);
                },
                function ($std, $next) {
                    $std->value++;

                    return $next($std);
                },
            ])->finally(function ($std): void {
                $this->assertSame(3, $std->value);

                $std->value++;
            })->then(function ($std) {
                $std->value++;

                return $std;
            });

        $this->assertSame(4, $std->value);
        $this->assertSame(4, $result->value);
    }

    public function testPipelineFinallyWhenExceptionOccurs()
    {
        $std = new stdClass();

        $this->expectExceptionObject(new Exception('My Exception: 1'));

        try {
            (new Pipeline(new Container))
                ->send($std)
                ->through([
                    function ($std, $next) {
                        $std->value = 1;

                        return $next($std);
                    },
                    function ($std) {
                        throw new Exception('My Exception: '.$std->value);
                    },
                ])->finally(function ($std): void {
                    $this->assertSame(1, $std->value);

                    $std->value++;
                })->then(function ($std) {
                    $std->value = 0;

                    return $std;
                });
        } catch (Exception $e) {
            $this->assertSame('My Exception: 1', $e->getMessage());
            $this->assertSame(2, $std->value);

            throw $e;
        }
    }

    public function testPipesRunInOrderAndUnwindInReverse()
    {
        $log = [];
        $pipe = function ($name) use (&$log) {
            return function ($piped, $next) use ($name, &$log) {
                $log[] = "before {$name}";
                $result = $next($piped.$name);
                $log[] = "after {$name}";

                return $result;
            };
        };

        $result = (new Pipeline(new Container))
            ->send('')
            ->through([$pipe('a'), $pipe('b'), $pipe('c')])
            ->then(function ($piped) use (&$log) {
                $log[] = 'destination';

                return $piped;
            });

        $this->assertSame('abc', $result);
        $this->assertSame(['before a', 'before b', 'before c', 'destination', 'after c', 'after b', 'after a'], $log);
    }

    public function testPipesAfterAShortCircuitAreNeverResolved()
    {
        $container = new Container;
        $resolved = false;
        $container->bind('pipeline.unreached', function () use (&$resolved) {
            $resolved = true;

            return new PipelineTestPipeTwo;
        });

        $result = (new Pipeline($container))
            ->send('foo')
            ->through([fn ($piped, $next) => 'stopped', 'pipeline.unreached'])
            ->thenReturn();

        $this->assertSame('stopped', $result);
        $this->assertFalse($resolved);
    }

    public function testNextCanBeInvokedMoreThanOnceAndAfterThePipelineReturned()
    {
        $kept = null;

        $result = (new Pipeline(new Container))
            ->send('x')
            ->through([
                function ($piped, $next) use (&$kept) {
                    $kept = $next;

                    return $next($piped.'1').'|'.$next($piped.'2');
                },
                fn ($piped, $next) => $next($piped.'!'),
            ])
            ->thenReturn();

        $this->assertSame('x1!|x2!', $result);
        $this->assertInstanceOf(Closure::class, $kept);
        $this->assertSame('later!', $kept('later'));
    }

    public function testExceptionFromALaterPipeCanBeCaughtByAnEarlierPipe()
    {
        $result = (new Pipeline(new Container))
            ->send('foo')
            ->through([
                function ($piped, $next) {
                    try {
                        return $next($piped);
                    } catch (RuntimeException $e) {
                        return 'caught '.$e->getMessage();
                    }
                },
                function () {
                    throw new RuntimeException('from pipe');
                },
            ])
            ->thenReturn();

        $this->assertSame('caught from pipe', $result);
    }

    public function testSubclassHooksAreAppliedToEveryPipeAndTheDestination()
    {
        $pipeline = new PipelineTestHookedPipeline(new Container);

        $result = $pipeline
            ->send(1)
            ->through([
                new PipelineTestIncrementPipe,
                PipelineTestIncrementPipe::class,
                function () {
                    throw new RuntimeException('handled');
                },
            ])
            ->thenReturn();

        $this->assertSame('handled!!', $result);
        $this->assertSame(2, $pipeline->carried);

        $this->assertSame('destination', (new PipelineTestHookedPipeline(new Container))->send(1)->through([])->then(function () {
            throw new RuntimeException('destination');
        }));
    }

    public function testSubclassOverridingCarryStillBuildsEverySlice()
    {
        $pipeline = new PipelineTestCustomCarryPipeline(new Container);

        $result = $pipeline
            ->send('foo')
            ->through([PipelineTestPipeTwo::class, fn ($piped, $next) => $next($piped)])
            ->thenReturn();

        $this->assertSame('foo', $result);
        $this->assertSame(2, $pipeline->slices);
        $this->assertSame(1, $pipeline->destinations);

        unset($_SERVER['__test.pipe.one']);
    }

    public function testChangingPipesWhileAPipelineRunsDoesNotAffectTheRunningPipeline()
    {
        $pipeline = new Pipeline(new Container);

        $result = $pipeline
            ->send('a')
            ->through([
                function ($piped, $next) use ($pipeline) {
                    $pipeline->through([fn ($piped, $next) => 'replaced']);

                    return $next($piped.'b');
                },
                fn ($piped, $next) => $next($piped.'c'),
            ])
            ->thenReturn();

        $this->assertSame('abc', $result);
        $this->assertSame('replaced', $pipeline->send('a')->thenReturn());
    }
}

class PipelineTestPipeOne
{
    public function handle($piped, $next)
    {
        $_SERVER['__test.pipe.one'] = $piped;

        return $next($piped);
    }

    public function differentMethod($piped, $next)
    {
        return $next($piped);
    }
}

class PipelineTestPipeTwo
{
    public function __invoke($piped, $next)
    {
        $_SERVER['__test.pipe.one'] = $piped;

        return $next($piped);
    }
}

class PipelineTestParameterPipe
{
    public function handle($piped, $next, $parameter1 = null, $parameter2 = null)
    {
        $_SERVER['__test.pipe.parameters'] = [$parameter1, $parameter2];

        return $next($piped);
    }
}

class PipelineTestIncrementPipe
{
    public function handle($piped, $next)
    {
        return $next($piped + 1);
    }
}

class PipelineTestHookedPipeline extends Pipeline
{
    public $carried = 0;

    protected function handleCarry($carry)
    {
        $this->carried++;

        return is_string($carry) ? $carry.'!' : $carry;
    }

    protected function handleException($passable, Throwable $e)
    {
        return $e->getMessage();
    }
}

class PipelineTestCustomCarryPipeline extends Pipeline
{
    public $slices = 0;

    public $destinations = 0;

    protected function carry()
    {
        $carry = parent::carry();

        return function ($stack, $pipe) use ($carry) {
            $this->slices++;

            return $carry($stack, $pipe);
        };
    }

    protected function prepareDestination(Closure $destination)
    {
        $this->destinations++;

        return parent::prepareDestination($destination);
    }
}
