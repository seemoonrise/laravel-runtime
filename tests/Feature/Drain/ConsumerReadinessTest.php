<?php

// Feature tests for ConsumerReadiness: a worker process proves it can reach its queue backend with one round trip
// (size() on each of its queues) at its first loop, and leaves a marker the drain loop reads. It must never pause
// or break the worker: Looping is dispatched with until(), so returning false would pause it.

namespace Moonrise\Runtime\Tests\Feature\Drain;

use Illuminate\Queue\Connectors\ConnectorInterface;
use Illuminate\Queue\Events\Looping;
use Moonrise\Runtime\Drain\ConsumerReadiness;
use Moonrise\Runtime\Tests\Support\RecordingConnector;
use Moonrise\Runtime\Tests\Support\RecordingQueue;
use Moonrise\Runtime\Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;

final class ConsumerReadinessTest extends TestCase
{
    private string $marker;

    protected function setUp(): void
    {
        parent::setUp();

        $this->marker = sys_get_temp_dir().'/moonrise-ready-'.bin2hex(random_bytes(6)).'/consumer-ready';
        $this->app['queue']->addConnector('recording', fn () => new RecordingConnector);
        config()->set('queue.connections.backend', ['driver' => 'recording']);
    }

    protected function tearDown(): void
    {
        @unlink($this->marker);
        @rmdir(dirname($this->marker));

        parent::tearDown();
    }

    #[Test]
    public function a_consumer_is_not_ready_before_its_first_round_trip(): void
    {
        $this->assertFalse($this->readiness()->isReady());
    }

    #[Test]
    public function a_round_trip_to_every_queue_marks_the_consumer_ready(): void
    {
        $response = $this->readiness()->handle(new Looping('backend', 'leads,leads-background'));

        $this->assertNull($response, 'A Looping listener must never return a value: false would pause the worker.');
        $this->assertSame(['leads', 'leads-background'], $this->backend()->sizeAsked);
        $this->assertTrue($this->readiness()->isReady());
    }

    #[Test]
    public function a_failed_round_trip_leaves_it_not_ready_without_stopping_the_worker(): void
    {
        $this->app['queue']->addConnector('broken', fn () => new class implements ConnectorInterface
        {
            public function connect(array $config): RecordingQueue
            {
                return new class extends RecordingQueue
                {
                    public function size($queue = null): int
                    {
                        throw new RuntimeException('Connection refused');
                    }
                };
            }
        });
        config()->set('queue.connections.backend', ['driver' => 'broken']);

        $response = $this->readiness()->handle(new Looping('backend', 'default'));

        $this->assertNull($response);
        $this->assertFalse($this->readiness()->isReady());
    }

    #[Test]
    public function once_ready_later_loops_make_no_round_trip(): void
    {
        $readiness = $this->readiness();
        $readiness->handle(new Looping('backend', 'default'));
        $readiness->handle(new Looping('backend', 'default'));
        $this->readiness()->handle(new Looping('backend', 'default'));

        $this->assertSame(['default'], $this->backend()->sizeAsked);
    }

    private function readiness(): ConsumerReadiness
    {
        return new ConsumerReadiness($this->app['queue'], $this->marker);
    }

    private function backend(): RecordingQueue
    {
        return $this->app['queue']->connection('backend');
    }
}
