<?php

namespace Illuminate\Tests\View;

use Illuminate\Filesystem\Filesystem;
use Illuminate\View\Engines\PhpEngine;
use PHPUnit\Framework\TestCase;

class ViewPhpEngineTest extends TestCase
{
    public function testViewsMayBeProperlyRendered()
    {
        $engine = new PhpEngine(new Filesystem);
        $this->assertSame('Hello World
', $engine->get(__DIR__.'/Fixtures/basic.php'));
    }

    public function testAPathThatWasEvaluatedBeforeIsEvaluatedAgain()
    {
        $engine = new PhpEngine(new Filesystem);

        $first = $engine->get(__DIR__.'/Fixtures/basic.php');
        $second = $engine->get(__DIR__.'/Fixtures/basic.php');

        $this->assertSame($first, $second);
    }

    public function testAPathThatWasRemovedAfterBeingEvaluatedFailsWithAMissingFileError()
    {
        $path = sys_get_temp_dir().'/php_engine_removed_'.uniqid().'.php';
        file_put_contents($path, 'Hello');

        $engine = new PhpEngine(new Filesystem);
        $this->assertSame('Hello', $engine->get($path));

        unlink($path);
        clearstatcache(true, $path);

        set_error_handler(function ($level, $message, $file, $line) {
            throw new \ErrorException($message, 0, $level, $file, $line);
        });

        try {
            $this->expectException(\ErrorException::class);
            $this->expectExceptionMessage('No such file or directory');
            $engine->get($path);
        } finally {
            restore_error_handler();
        }
    }
}
