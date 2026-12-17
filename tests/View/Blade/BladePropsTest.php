<?php

namespace Illuminate\Tests\View\Blade;

use Illuminate\View\ComponentAttributeBag;

class BladePropsTest extends AbstractBladeTestCase
{
    public function testPropsAreCompiled()
    {
        $this->assertSame('<?php $attributes ??= new \Illuminate\View\ComponentAttributeBag;

[$__assign, $attributes, $__rest] = \Illuminate\View\ComponentAttributeBag::resolveProps($attributes, ([\'one\' => true, \'two\' => \'string\']));

foreach ($__assign as [$__key, $__value]) {
    $$__key = $$__key ?? $__value;
}

unset($__assign);

if ($__rest) {
    $__defined_vars = get_defined_vars();

    foreach ($__rest as $__key) {
        if (array_key_exists($__key, $__defined_vars)) unset($$__key);
    }
}

unset($__defined_vars, $__rest, $__key, $__value); ?>', $this->compiler->compileString('@props([\'one\' => true, \'two\' => \'string\'])'));
    }

    public function testPropsAreExtractedFromParentAttributesCorrectly()
    {
        $test1 = $test2 = $test4 = null;

        $attributes = new ComponentAttributeBag(['test1' => 'value1', 'test2' => 'value2', 'test3' => 'value3']);

        $template = $this->compiler->compileString('@props([\'test1\' => \'default\', \'test2\', \'test4\' => \'default\'])');

        ob_start();
        eval(" ?> $template <?php ");
        ob_get_clean();

        $this->assertSame('value1', $test1);
        $this->assertSame('value2', $test2);
        $this->assertFalse(isset($test3));
        $this->assertSame('default', $test4);

        $this->assertNull($attributes->get('test1'));
        $this->assertNull($attributes->get('test2'));
        $this->assertSame('value3', $attributes->get('test3'));
    }

    public function testPropsKeepExistingVariablesKebabAttributesAndShadowingRules()
    {
        $title = 'from-scope';
        $slot = 'slot-value';
        $body = null;

        $attributes = new ComponentAttributeBag(['title' => 'attr', 'data-x' => 'dx', 'body' => 'b', 'slot' => 'shadow', 'class' => 'c']);

        $template = $this->compiler->compileString('@props([\'title\', \'dataX\' => \'d\', \'body\' => \'dflt\', \'size\' => \'md\'])');

        ob_start();
        eval(" ?> $template <?php ");
        ob_get_clean();

        $this->assertSame('from-scope', $title);
        $this->assertSame('b', $body);
        $this->assertSame('md', $size);
        $this->assertSame('d', $dataX);
        $this->assertSame('dx', ${'data-x'});
        $this->assertFalse(isset($slot));
        $this->assertSame(['slot' => 'shadow', 'class' => 'c'], $attributes->getAttributes());
    }
}
