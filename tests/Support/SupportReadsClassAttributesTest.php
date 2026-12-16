<?php

namespace Illuminate\Tests\Support;

use Attribute;
use Illuminate\Support\Traits\ReadsClassAttributes;
use PHPUnit\Framework\TestCase;

class SupportReadsClassAttributesTest extends TestCase
{
    public function testAttributesAreReadFromClassTraitsAndParents()
    {
        $reader = new ReadsClassAttributesTestReader;

        $this->assertSame(5, $reader->value(new ReadsClassAttributesTestChild, ReadsClassAttributesTestTries::class, 'tries'));
        $this->assertSame('high', $reader->value(new ReadsClassAttributesTestChild, ReadsClassAttributesTestQueue::class, 'queue'));
        $this->assertSame('low', $reader->value(new ReadsClassAttributesTestOverride, ReadsClassAttributesTestQueue::class, 'queue'));
        $this->assertSame('runtime', $reader->value(tap(new ReadsClassAttributesTestChild, fn ($job) => $job->queue = 'runtime'), ReadsClassAttributesTestQueue::class, 'queue'));
        $this->assertTrue($reader->value(new ReadsClassAttributesTestChild, ReadsClassAttributesTestFlag::class));
        $this->assertSame('default', $reader->value(new ReadsClassAttributesTestChild, ReadsClassAttributesTestMissing::class, 'missing', 'default'));

        [, $declaring] = $reader->instance(new ReadsClassAttributesTestChild, ReadsClassAttributesTestTries::class);
        $this->assertSame(ReadsClassAttributesTestChild::class, $declaring);

        [, $declaring] = $reader->instance(new ReadsClassAttributesTestChild, ReadsClassAttributesTestQueue::class);
        $this->assertSame(ReadsClassAttributesTestParent::class, $declaring);
    }

    public function testEveryReadReturnsAFreshAttributeInstance()
    {
        $reader = new ReadsClassAttributesTestReader;

        [$first] = $reader->instance(new ReadsClassAttributesTestChild, ReadsClassAttributesTestBag::class);
        $first->items[] = 'mutated';
        [$second] = $reader->instance(new ReadsClassAttributesTestChild, ReadsClassAttributesTestBag::class);

        $this->assertNotSame($first, $second);
        $this->assertSame(['a'], $second->items);
    }

    public function testAttributeConstructorExceptionsAreSwallowedEveryTime()
    {
        $reader = new ReadsClassAttributesTestReader;

        foreach ([1, 2] as $attempt) {
            [$instance, $declaring] = $reader->instance(new ReadsClassAttributesTestBoom, ReadsClassAttributesTestExplodes::class);

            $this->assertNull($instance);
            $this->assertSame(ReadsClassAttributesTestBoom::class, $declaring);
        }
    }
}

class ReadsClassAttributesTestReader
{
    use ReadsClassAttributes;

    public function value($target, $attribute, $property = null, $default = null)
    {
        return $this->getAttributeValue($target, $attribute, $property, $default);
    }

    public function instance($target, $attribute)
    {
        $instance = $this->getAttributeInstance($target, $attribute, $declaring);

        return [$instance, $declaring?->getName()];
    }
}

#[Attribute(Attribute::TARGET_CLASS)]
class ReadsClassAttributesTestTries
{
    public function __construct(public int $tries)
    {
    }
}

#[Attribute(Attribute::TARGET_CLASS)]
class ReadsClassAttributesTestQueue
{
    public function __construct(public string $queue)
    {
    }
}

#[Attribute(Attribute::TARGET_CLASS)]
class ReadsClassAttributesTestFlag
{
}

#[Attribute(Attribute::TARGET_CLASS)]
class ReadsClassAttributesTestMissing
{
}

#[Attribute(Attribute::TARGET_CLASS)]
class ReadsClassAttributesTestBag
{
    public function __construct(public array $items = [])
    {
    }
}

#[Attribute(Attribute::TARGET_CLASS)]
class ReadsClassAttributesTestExplodes
{
    public function __construct()
    {
        throw new \RuntimeException('boom');
    }
}

#[ReadsClassAttributesTestTries(5)]
#[ReadsClassAttributesTestBag(['a'])]
trait ReadsClassAttributesTestTrait
{
}

#[ReadsClassAttributesTestQueue('high')]
#[ReadsClassAttributesTestFlag]
class ReadsClassAttributesTestParent
{
    public $queue;
}

class ReadsClassAttributesTestChild extends ReadsClassAttributesTestParent
{
    use ReadsClassAttributesTestTrait;
}

class ReadsClassAttributesTestOverride extends ReadsClassAttributesTestParent
{
    public $queue = 'low';
}

#[ReadsClassAttributesTestExplodes]
class ReadsClassAttributesTestBoom
{
}
