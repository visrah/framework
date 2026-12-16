<?php

namespace Illuminate\Tests\Session;

use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Session\SessionManager;
use Illuminate\Session\Store;
use Illuminate\Support\Carbon;
use Illuminate\Support\DateFactory;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Response;

class StartSessionCookieExpirationTest extends TestCase
{
    protected function tearDown(): void
    {
        Carbon::setTestNow();
        DateFactory::useDefault();
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);

        parent::tearDown();
    }

    public function testCookieExpiresAfterTheSessionLifetime()
    {
        // Other tests in the same process may leave a frozen "now" behind.
        Carbon::setTestNow();
        DateFactory::useDefault();

        $before = time();
        $cookie = $this->cookie(['lifetime' => 30]);

        $this->assertGreaterThanOrEqual($before + 1800, $cookie->getExpiresTime());
        $this->assertLessThanOrEqual(time() + 1800, $cookie->getExpiresTime());
    }

    public function testCookieExpiresWhenTheBrowserClosesWhenConfigured()
    {
        $this->assertSame(0, $this->cookie(['lifetime' => 30, 'expire_on_close' => true])->getExpiresTime());
    }

    public function testCookieExpirationFollowsTheMockedClock()
    {
        Carbon::setTestNow(Carbon::create(2001, 2, 3, 4, 5, 6, 'UTC'));

        $this->assertSame(Carbon::create(2001, 2, 3, 4, 35, 6, 'UTC')->getTimestamp(), $this->cookie(['lifetime' => 30])->getExpiresTime());
    }

    public function testCookieExpirationFollowsACustomDateHandler()
    {
        Date::useCallable(fn ($date) => $date->startOfDay());

        $this->assertSame(Carbon::now()->addMinutes(30)->startOfDay()->getTimestamp(), $this->cookie(['lifetime' => 30])->getExpiresTime());
    }

    public function testCookieExpirationFollowsAnOverriddenMethod()
    {
        $cookie = $this->cookie(['lifetime' => 30], new class($this->manager(['lifetime' => 30])) extends StartSession
        {
            protected function getCookieExpirationDate()
            {
                return 1234567890;
            }
        });

        $this->assertSame(1234567890, $cookie->getExpiresTime());
    }

    protected function cookie(array $config, ?StartSession $middleware = null)
    {
        $middleware ??= new StartSession($this->manager($config));

        $response = new Response;

        (fn () => $this->addCookieToResponse($response, new Store('laravel_session', new ArraySessionHandler(10))))->call($middleware);

        return $response->headers->getCookies()[0];
    }

    protected function manager(array $config): SessionManager
    {
        $container = new Container;
        $container->instance('config', new Repository(['session' => $config + [
            'driver' => 'array', 'expire_on_close' => false, 'path' => '/', 'domain' => null, 'secure' => false,
        ]]));
        $container->instance('date', new DateFactory);

        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($container);

        return new SessionManager($container);
    }
}
