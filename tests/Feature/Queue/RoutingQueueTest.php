<?php

// Feature tests for the "moonrise" queue connection: jobs keep calling onQueue('x') and land on the
// real connection that queue is placed on (SQS for Lambda, Redis or database for containers).
// Queue::fake() is not used on purpose: it replaces the queue manager, so routing would never run.

namespace Moonrise\Runtime\Tests\Feature\Queue;

use Illuminate\Support\Facades\Queue;
use InvalidArgumentException;
use LogicException;
use Moonrise\Runtime\Queue\RoutingQueue;
use Moonrise\Runtime\Tests\Support\ProbeJob;
use Moonrise\Runtime\Tests\Support\RecordingConnector;
use Moonrise\Runtime\Tests\Support\RecordingQueue;
use Moonrise\Runtime\Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;

final class RoutingQueueTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        $app['config']->set('queue.default', 'moonrise');
        $app['config']->set('queue.connections.moonrise', [
            'driver' => 'moonrise',
            'queue' => 'default',
            'routes' => [
                'speed-tests' => 'lambda',
                'billing' => 'lambda',
                'thumbnails-fast' => ['connection' => 'lambda', 'queue' => 'moonrise-m0-thumbnails-fast'],
            ],
            'fallback' => 'containers',
        ]);
        $app['config']->set('queue.connections.lambda', ['driver' => 'recorder']);
        $app['config']->set('queue.connections.containers', ['driver' => 'recorder']);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->app['queue']->extend('recorder', fn () => new RecordingConnector);
    }

    #[Test]
    public function the_moonrise_connection_is_a_routing_queue(): void
    {
        $this->assertInstanceOf(RoutingQueue::class, Queue::connection('moonrise'));
    }

    #[Test]
    public function a_job_on_a_lambda_queue_is_pushed_to_the_lambda_connection(): void
    {
        ProbeJob::dispatch()->onQueue('speed-tests');

        $this->assertSame(['speed-tests'], $this->recorder('lambda')->pushedQueues());
        $this->assertSame([], $this->recorder('containers')->pushedQueues());
    }

    #[Test]
    public function a_job_on_any_other_queue_falls_back_to_the_containers_connection(): void
    {
        ProbeJob::dispatch()->onQueue('thumbnails');

        $this->assertSame(['thumbnails'], $this->recorder('containers')->pushedQueues());
        $this->assertSame([], $this->recorder('lambda')->pushedQueues());
    }

    #[Test]
    public function a_job_without_a_queue_uses_the_default_queue_name(): void
    {
        ProbeJob::dispatch();

        $this->assertSame(['default'], $this->recorder('containers')->pushedQueues());
    }

    #[Test]
    public function a_delayed_job_keeps_its_delay_and_is_routed(): void
    {
        ProbeJob::dispatch()->onQueue('billing')->delay(30);

        $this->assertSame([[30, 'billing']], $this->recorder('lambda')->delayedPushes());
    }

    #[Test]
    public function bulk_pushes_go_to_the_connection_of_their_queue(): void
    {
        Queue::connection('moonrise')->bulk([new ProbeJob, new ProbeJob], '', 'speed-tests');

        $this->assertSame(['speed-tests', 'speed-tests'], $this->recorder('lambda')->pushedQueues());
    }

    #[Test]
    public function raw_payloads_are_routed_by_queue_name(): void
    {
        Queue::connection('moonrise')->pushRaw('{"job":"probe"}', 'speed-tests', ['delay' => 5]);

        $this->assertSame([['{"job":"probe"}', 'speed-tests', ['delay' => 5]]], $this->recorder('lambda')->raw);
        $this->assertSame([], $this->recorder('containers')->raw);
    }

    #[Test]
    public function size_is_read_from_the_connection_that_owns_the_queue(): void
    {
        $this->recorder('lambda')->sizes['speed-tests'] = 7;

        $this->assertSame(7, Queue::connection('moonrise')->size('speed-tests'));
    }

    #[Test]
    public function workers_must_not_pop_from_the_routing_connection(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('real connection');

        Queue::connection('moonrise')->pop('speed-tests');
    }

    #[Test]
    public function a_queue_with_a_physical_name_is_pushed_under_that_name(): void
    {
        ProbeJob::dispatch()->onQueue('thumbnails-fast');

        $this->assertSame(['moonrise-m0-thumbnails-fast'], $this->recorder('lambda')->pushedQueues());
    }

    #[Test]
    public function size_uses_the_physical_queue_name(): void
    {
        $this->recorder('lambda')->sizes['moonrise-m0-thumbnails-fast'] = 3;

        $this->assertSame(3, Queue::connection('moonrise')->size('thumbnails-fast'));
    }

    #[Test]
    public function a_partial_queue_fake_lets_excepted_jobs_through_to_the_real_connection(): void
    {
        $lambda = $this->recorder('lambda');
        Queue::fake()->except([ProbeJob::class]);

        ProbeJob::dispatch()->onQueue('speed-tests');

        $this->assertSame(['speed-tests'], $lambda->pushedQueues());
    }

    #[Test]
    public function after_commit_on_the_router_is_refused_rather_than_ignored(): void
    {
        config()->set('queue.connections.moonrise.after_commit', true);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('after_commit');

        Queue::connection('moonrise');
    }

    private function recorder(string $connection): RecordingQueue
    {
        return Queue::connection($connection);
    }
}
