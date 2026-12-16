<?php

namespace Illuminate\Tests\Queue;

use Illuminate\Queue\SerializesModels;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

class SerializesModelsPlanTest extends TestCase
{
    public function testSerializedPayloadMatchesNativeLayout()
    {
        $job = new SerializesModelsPlanChildJob;
        $job->public = 'changed';
        $job->setPrivate('secret');

        $expected = 'O:'.strlen(SerializesModelsPlanChildJob::class).':"'.SerializesModelsPlanChildJob::class.'":2:{'
            .'s:6:"public";s:7:"changed";'
            .'s:'.(strlen(SerializesModelsPlanChildJob::class) + 9).':"'."\0".SerializesModelsPlanChildJob::class."\0".'private";s:6:"secret";}';

        $this->assertSame($expected, serialize($job));

        // The cached plan is reused for subsequent instances and calls...
        $this->assertSame($expected, serialize($job));

        $copy = unserialize(serialize($job));

        $this->assertSame('changed', $copy->public);
        $this->assertSame('secret', $copy->getPrivate());
        $this->assertSame([1], $copy->getProtected());
        $this->assertSame('parent', $copy->getParentPrivate());
        $this->assertFalse((new ReflectionProperty($copy, 'typed'))->isInitialized($copy));
    }

    public function testDefaultValuesStaticAndUninitializedPropertiesAreSkipped()
    {
        $this->assertSame(
            'O:'.strlen(SerializesModelsPlanChildJob::class).':"'.SerializesModelsPlanChildJob::class.'":0:{}',
            serialize(new SerializesModelsPlanChildJob)
        );
    }

    public function testGetPropertyValueHookIsUsedOnEveryCall()
    {
        $job = new SerializesModelsPlanHookJob;

        $this->assertStringContainsString('s:5:"value";i:10;', serialize($job));

        $job->multiplier = 3;

        $this->assertStringContainsString('s:5:"value";i:3;', serialize($job));
    }
}

class SerializesModelsPlanParentJob
{
    use SerializesModels;

    private $parentPrivate = 'parent';

    public function getParentPrivate()
    {
        return $this->parentPrivate;
    }
}

class SerializesModelsPlanChildJob extends SerializesModelsPlanParentJob
{
    public static $static = 'static';

    public $public = 'default';

    private $private = 'default';

    protected $protected = [1];

    public int $typed;

    public function __construct()
    {
        $this->protected = [1];
    }

    public function setPrivate($value)
    {
        $this->private = $value;
    }

    public function getPrivate()
    {
        return $this->private;
    }

    public function getProtected()
    {
        return $this->protected;
    }
}

class SerializesModelsPlanHookJob
{
    use SerializesModels;

    public $value = 1;

    public $multiplier = 10;

    protected function getPropertyValue(ReflectionProperty $property)
    {
        $value = $property->getValue($this);

        return $property->getName() === 'value' ? $value * $this->multiplier : $value;
    }
}
