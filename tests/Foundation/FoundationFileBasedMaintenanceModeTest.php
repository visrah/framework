<?php

namespace Illuminate\Tests\Foundation;

use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\FileBasedMaintenanceMode;
use PHPUnit\Framework\TestCase;

class FoundationFileBasedMaintenanceModeTest extends TestCase
{
    protected $storage;

    protected function setUp(): void
    {
        parent::setUp();

        $this->storage = sys_get_temp_dir().'/laravel-maintenance-'.uniqid();
        mkdir($this->storage.'/framework', 0777, true);
    }

    protected function tearDown(): void
    {
        (new Filesystem)->deleteDirectory($this->storage);

        Container::setInstance(null);

        parent::tearDown();
    }

    public function testEachCheckSeesTheFileByDefault()
    {
        $this->app([]);
        $mode = new FileBasedMaintenanceMode;

        $this->assertFalse($mode->active());

        file_put_contents($this->storage.'/framework/down', '{"status":503}');
        $this->assertTrue($mode->active());

        unlink($this->storage.'/framework/down');
        $this->assertFalse($mode->active());
    }

    public function testChecksMayBeReusedWhenConfigured()
    {
        $this->app(['app' => ['maintenance' => ['cache_seconds' => 60]]]);
        $mode = new FileBasedMaintenanceMode;

        $this->assertFalse($mode->active());

        // Another process taking the application down is seen once the reused check expires...
        file_put_contents($this->storage.'/framework/down', '{"status":503}');
        $this->assertFalse($mode->active());

        // Changes made through the driver are seen at once...
        $mode->activate(['status' => 503]);
        $this->assertTrue($mode->active());
        $this->assertSame(['status' => 503], $mode->data());

        $mode->deactivate();
        $this->assertFalse($mode->active());
        $this->assertFalse((new FileBasedMaintenanceMode)->active());
    }

    public function testReadingDataAfterTheFileIsRemovedForgetsTheReusedCheck()
    {
        $this->app(['app' => ['maintenance' => ['cache_seconds' => 60]]]);
        $mode = new FileBasedMaintenanceMode;

        $mode->activate(['status' => 503]);
        $this->assertTrue($mode->active());

        unlink($this->storage.'/framework/down');

        set_error_handler(fn () => true);

        try {
            $mode->data();
        } catch (\Throwable) {
            //
        } finally {
            restore_error_handler();
        }

        $this->assertFalse($mode->active());
    }

    protected function app(array $config): void
    {
        $app = new Application($this->storage);
        $app->useStoragePath($this->storage);
        $app->instance('config', new Repository($config));

        Container::setInstance($app);
    }
}
