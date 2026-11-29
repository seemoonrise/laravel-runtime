<?php

// Feature tests for what Laravel promises staying true through the router: afterCommit on the concrete connection holds a routed dispatch until the transaction commits; a batch lands on one placement, and a bulk whose jobs would land on different placements pushes nothing; a chain's next step goes where its queue is placed when that step is dispatched; and a unique job dispatched twice through the router is pushed once.

namespace Moonrise\Runtime\Tests\Feature\Queue;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Moonrise\Runtime\Queue\Exceptions\BulkSpansQueues;
use Moonrise\Runtime\Queue\LogicalQueueStamp;
use Moonrise\Runtime\Tests\Support\ProbeJob;
use Moonrise\Runtime\Tests\Support\Queue\BatchedProbeJob;
use Moonrise\Runtime\Tests\Support\Queue\QueueAttributeJob;
use Moonrise\Runtime\Tests\Support\Queue\RoutesQueues;
use Moonrise\Runtime\Tests\Support\Queue\UniqueProbeJob;
use Moonrise\Runtime\Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;

final class RoutedQueueSemanticsTest extends TestCase
{
    use RoutesQueues;

    protected function defineEnvironment($app): void
    {
        $this->useRoutedQueues($app);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->createQueueTables();
    }

    protected function tearDown(): void
    {
        $this->forgetRedisKeys();

        parent::tearDown();
    }

    #[Test]
    public function after_commit_on_the_concrete_connection_holds_a_routed_dispatch_until_commit(): void
    {
        config()->set('queue.connections.database.after_commit', true);

        DB::transaction(function (): void {
            ProbeJob::dispatch()->onQueue('reports');

            $this->assertSame(0, DB::table('jobs')->count(), 'Nothing is queued inside the transaction.');
        });

        $this->assertCount(1, $this->databasePayloads('reports-db'));
    }

    #[Test]
    public function a_batch_lands_on_one_placement(): void
    {
        Bus::batch([new BatchedProbeJob, new BatchedProbeJob, new BatchedProbeJob])->onQueue('reports')->dispatch();

        $this->assertCount(3, $this->databasePayloads('reports-db'));
        $this->assertSame([], $this->sqsPayloads());
    }

    #[Test]
    public function a_bulk_whose_jobs_land_on_different_placements_pushes_nothing_and_says_which(): void
    {
        $this->requireRedis();

        try {
            Queue::connection('moonrise')->bulk([(new ProbeJob)->onQueue('reports'), (new ProbeJob)->onQueue('default')]);
            $this->fail('A bulk across two placements must be refused.');
        } catch (BulkSpansQueues $refused) {
            $this->assertStringContainsString('reports (database: reports-db)', $refused->getMessage());
            $this->assertStringContainsString('default (redis: default)', $refused->getMessage());
        }

        $this->assertSame([], $this->databasePayloads('reports-db'));
        $this->assertSame([], $this->redisPayloads('default'));
    }

    #[Test]
    public function a_bulk_whose_jobs_name_two_queues_on_one_placement_pushes_nothing(): void
    {
        config()->set('moonrise.queues.routes', json_encode(['routes' => [...self::routes()['routes'], 'invoices' => ['connection' => 'database', 'queue' => 'reports-db']]]));
        $this->forgetTheRouterConnection();

        $this->expectException(BulkSpansQueues::class);

        try {
            Queue::connection('moonrise')->bulk([(new ProbeJob)->onQueue('reports'), (new ProbeJob)->onQueue('invoices')]);
        } finally {
            $this->assertSame([], $this->databasePayloads('reports-db'), 'Each job would have lost its own logical queue.');
        }
    }

    #[Test]
    public function a_bulk_follows_laravel_13s_queue_attribute(): void
    {
        $this->requireQueueAttributes();

        Queue::connection('moonrise')->bulk([new QueueAttributeJob, new QueueAttributeJob]);

        $this->assertSame(['reports', 'reports'], array_column($this->databasePayloads('reports-db'), LogicalQueueStamp::KEY));
    }

    #[Test]
    public function a_bulk_whose_jobs_share_a_queue_goes_to_its_placement(): void
    {
        Queue::connection('moonrise')->bulk([(new ProbeJob)->onQueue('reports'), (new ProbeJob)->onQueue('reports')]);

        $this->assertSame(['reports', 'reports'], array_column($this->databasePayloads('reports-db'), LogicalQueueStamp::KEY));
    }

    #[Test]
    public function a_chains_next_step_goes_where_its_queue_is_placed_when_it_is_dispatched(): void
    {
        $this->requireRedis();
        Bus::chain([new ProbeJob, new ProbeJob])->onQueue('reports')->dispatch();
        $this->assertCount(1, $this->databasePayloads('reports-db'));

        config()->set('moonrise.queues.routes', json_encode(['routes' => [...self::routes()['routes'], 'reports' => ['connection' => 'redis', 'queue' => 'reports-redis']]]));
        $this->forgetTheRouterConnection();

        Artisan::call('queue:work', ['connection' => 'database', '--queue' => 'reports-db', '--once' => true]);

        $this->assertSame([], $this->databasePayloads('reports-db'));
        $this->assertSame(['reports'], array_column($this->redisPayloads('reports-redis'), LogicalQueueStamp::KEY));
    }

    #[Test]
    public function a_unique_job_dispatched_twice_through_the_router_is_pushed_once(): void
    {
        UniqueProbeJob::dispatch()->onQueue('reports');
        UniqueProbeJob::dispatch()->onQueue('reports');

        $this->assertCount(1, $this->databasePayloads('reports-db'));
    }
}
