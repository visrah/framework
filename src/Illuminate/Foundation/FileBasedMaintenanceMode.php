<?php

namespace Illuminate\Foundation;

use Illuminate\Container\Container;
use Illuminate\Contracts\Foundation\MaintenanceMode as MaintenanceModeContract;

use function count;
use function file_exists;
use function microtime;

class FileBasedMaintenanceMode implements MaintenanceModeContract
{
    /**
     * The number of seconds a maintenance mode check may be reused, read from "app.maintenance.cache_seconds".
     *
     * @var float|null
     */
    private $cacheSeconds;

    /**
     * The recent maintenance mode checks, keyed by path, when they may be reused.
     *
     * @var array<string, array{float, bool}>
     */
    private static $checks = [];

    /**
     * Take the application down for maintenance.
     */
    public function activate(array $payload): void
    {
        file_put_contents(
            $path = $this->path(),
            json_encode($payload, JSON_PRETTY_PRINT)
        );

        unset(self::$checks[$path]);
    }

    /**
     * Take the application out of maintenance.
     */
    public function deactivate(): void
    {
        if ($this->active()) {
            unlink($this->path());
        }

        unset(self::$checks[$this->path()]);
    }

    /**
     * Determine if the application is currently down for maintenance.
     */
    public function active(): bool
    {
        // Long-lived workers may opt in to reusing a check briefly instead of checking the file system on every request...
        if (($this->cacheSeconds ??= $this->cacheSeconds()) <= 0) {
            return file_exists($this->path());
        }

        $path = $this->path();
        $now = microtime(true);

        if (isset(self::$checks[$path]) && self::$checks[$path][0] > $now) {
            return self::$checks[$path][1];
        }

        if (count(self::$checks) >= 64) {
            self::$checks = [];
        }

        self::$checks[$path] = [$now + $this->cacheSeconds, $active = file_exists($path)];

        return $active;
    }

    /**
     * Get the number of seconds a maintenance mode check may be reused.
     */
    private function cacheSeconds(): float
    {
        $container = Container::getInstance();

        return $container->bound('config')
            ? (float) $container->make('config')->get('app.maintenance.cache_seconds', 0)
            : 0.0;
    }

    /**
     * Get the data array which was provided when the application was placed into maintenance.
     */
    public function data(): array
    {
        $path = $this->path();

        // A reused check must not outlive the file it saw, should the file be removed meanwhile...
        if (isset(self::$checks[$path]) && ! file_exists($path)) {
            unset(self::$checks[$path]);
        }

        return json_decode(file_get_contents($path), true);
    }

    /**
     * Get the path where the file is stored that signals that the application is down for maintenance.
     */
    protected function path(): string
    {
        return storage_path('framework/down');
    }
}
