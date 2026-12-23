<?php

namespace Sixtec\Monitor\Tests\Feature;

use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Sixtec\Monitor\Probes\Queues;
use Sixtec\Monitor\Tests\TestCase;

/** Runs against a real Redis (database 15, own prefix) when TEST_REDIS_PORT is set. */
class RedisQueueTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (! getenv('TEST_REDIS_PORT') || ! extension_loaded('redis')) {
            $this->markTestSkipped('Set TEST_REDIS_PORT (and install ext-redis) to run.');
        }

        config([
            'queue.default' => 'redis',
            'queue.connections.redis' => ['driver' => 'redis', 'connection' => 'default', 'queue' => 'default', 'retry_after' => 90],
            'database.redis' => [
                'client' => 'phpredis',
                'options' => ['prefix' => 'sixtec_monitor_test_'],
                'default' => ['host' => '127.0.0.1', 'port' => (int) getenv('TEST_REDIS_PORT'), 'database' => 15],
            ],
            'sixtec-monitor.queues.names' => ['default', 'emails'],
        ]);

        $this->clearQueues();
    }

    protected function tearDown(): void
    {
        if (config('queue.default') === 'redis') {
            $this->clearQueues();
        }

        parent::tearDown();
    }

    private function clearQueues(): void
    {
        foreach (['default', 'emails'] as $queue) {
            Redis::del("queues:{$queue}", "queues:{$queue}:delayed", "queues:{$queue}:reserved", "queues:{$queue}:notify");
        }
    }

    /** @return array<string, mixed> */
    private function queues(): array
    {
        return collect([...app(Queues::class)->check()])->firstWhere('key', 'queues')->toArray();
    }

    public function test_an_empty_queue_is_ok(): void
    {
        $this->assertSame('ok', $this->queues()['status']);
        $this->assertSame(0, $this->queues()['metrics']['wait_seconds']);
    }

    public function test_a_job_nobody_picks_up_raises_the_status(): void
    {
        Queue::push('Job', [], 'emails');
        $this->queues();

        $this->travel(6)->minutes();
        $this->assertSame('warning', $this->queues()['status']);

        $this->travel(10)->minutes();
        $this->assertSame('critical', $this->queues()['status']);
        $this->assertSame('default: 0, emails: 1 · waiting 16 min', $this->queues()['message']);
    }

    public function test_a_scheduled_job_only_counts_after_its_time(): void
    {
        Queue::later(1800, 'Job');

        $this->travel(29)->minutes();
        $this->assertSame('ok', $this->queues()['status']);

        // No worker moves it to the queue: it is overdue in the delayed set.
        $this->travel(21)->minutes();
        $this->assertSame('critical', $this->queues()['status']);
        $this->assertSame(1200, $this->queues()['metrics']['wait_seconds']);
    }

    public function test_a_delayed_or_retried_job_is_not_old_when_it_reaches_the_queue(): void
    {
        foreach ([['delay' => 3600, 'attempts' => 0], ['delay' => null, 'attempts' => 1], ['attempts' => 0]] as $extra) {
            $this->clearQueues();
            Redis::rpush('queues:default', json_encode(['uuid' => 'a', 'job' => 'Job', 'createdAt' => now()->subHour()->getTimestamp(), ...$extra]));

            $this->assertSame('ok', $this->queues()['status']);

            // Still there in the next reports: now it is stuck.
            $this->travel(16)->minutes();
            $this->assertSame('critical', $this->queues()['status']);
        }
    }
}
