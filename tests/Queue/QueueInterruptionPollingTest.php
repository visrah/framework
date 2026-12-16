<?php

namespace Illuminate\Tests\Queue;

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Container\Container;
use Illuminate\Events\Dispatcher;
use Illuminate\Foundation\Exceptions\Handler;
use Illuminate\Contracts\Redis\Factory as Redis;
use Illuminate\Queue\QueueManager;
use Illuminate\Queue\RedisQueue;
use Illuminate\Queue\Worker;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\TestCase;

class QueueInterruptionPollingTest extends TestCase
{
    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function testSignalsAreCheckedOnEveryLoopByDefault()
    {
        $worker = $this->worker();

        foreach (range(1, 3) as $i) {
            $this->assertFalse($worker->shouldRestart(null));
            $this->assertSame([], $worker->paused('redis', ['default']));
        }

        $this->assertSame(3, $worker->restartChecks);
        $this->assertSame(3, $worker->manager->pausedChecks);
    }

    public function testSignalChecksCanBeThrottled()
    {
        $worker = $this->worker()->pollInterruptionsEvery(5);

        $worker->now = 100.0;
        $this->assertFalse($worker->shouldRestart(null));
        $this->assertSame([], $worker->paused('redis', ['default']));

        $worker->cache->forever('illuminate:queue:restart', 123);
        $worker->manager->pausedResult = ['default'];

        $worker->now = 104.9;
        $this->assertFalse($worker->shouldRestart(null));
        $this->assertSame([], $worker->paused('redis', ['default']));
        $this->assertSame(['default'], $worker->paused('redis', ['default', 'other']));

        $worker->now = 105.0;
        $this->assertTrue($worker->shouldRestart(null));
        $this->assertSame(['default'], $worker->paused('redis', ['default']));

        $this->assertSame(2, $worker->restartChecks);
        $this->assertSame(3, $worker->manager->pausedChecks);
    }

    public function testRedisMigrationRunsOnEveryPopByDefault()
    {
        $queue = new QueueInterruptionPollingRedisQueue(new QueueInterruptionPollingRedisFactory);

        $queue->runMigrate('queues:default');
        $queue->runMigrate('queues:default');

        $this->assertSame(4, $queue->migrations);
    }

    public function testRedisMigrationCanBeThrottledPerQueue()
    {
        Carbon::setTestNow(Carbon::createFromTimestamp(1000));

        $queue = (new QueueInterruptionPollingRedisQueue(new QueueInterruptionPollingRedisFactory))->setMigrationInterval(2);

        $queue->runMigrate('queues:default');
        $queue->runMigrate('queues:default');
        $queue->runMigrate('queues:other');
        $this->assertSame(4, $queue->migrations);

        Carbon::setTestNow(Carbon::createFromTimestamp(1002));
        $queue->runMigrate('queues:default');
        $this->assertSame(6, $queue->migrations);
    }

    protected function worker()
    {
        $worker = new QueueInterruptionPollingWorker(
            new QueueInterruptionPollingManager,
            new Dispatcher,
            new Handler(new Container),
            fn () => false,
        );

        $worker->setCache(new Repository(new ArrayStore));

        return $worker;
    }
}

class QueueInterruptionPollingWorker extends Worker
{
    public $now = 0.0;

    public $restartChecks = 0;

    public $manager;

    public $cache;

    public function shouldRestart($lastRestart)
    {
        return $this->queueShouldRestart($lastRestart);
    }

    public function paused($connection, array $queues)
    {
        return $this->getPausedQueues($connection, $queues);
    }

    protected function getTimestampOfLastQueueRestart()
    {
        $this->restartChecks++;

        return parent::getTimestampOfLastQueueRestart();
    }

    protected function currentTime()
    {
        return $this->now;
    }
}

class QueueInterruptionPollingManager extends QueueManager
{
    public $pausedChecks = 0;

    public $pausedResult = [];

    public function __construct()
    {
    }

    public function getPausedQueues($connection, $queues)
    {
        $this->pausedChecks++;

        return array_values(array_intersect($queues, $this->pausedResult));
    }
}

class QueueInterruptionPollingRedisQueue extends RedisQueue
{
    public $migrations = 0;

    public function runMigrate($queue)
    {
        $this->migrate($queue);
    }

    public function migrateExpiredJobs($from, $to)
    {
        $this->migrations++;

        return [];
    }
}

class QueueInterruptionPollingRedisFactory implements Redis
{
    public function connection($name = null)
    {
        throw new \LogicException('Redis should not be used.');
    }
}
