<?php

// Feature tests for M5-D3's stamp: every payload the router places carries its logical queue ("moonriseQueue"), on SQS, Redis and the database alike, for push, later and bulk, so job lines and retries can name the queue the app used. A push that bypasses the router (an explicit onConnection) carries none, and an existing key is never overwritten.

namespace Moonrise\Runtime\Tests\Feature\Queue;

use Illuminate\Queue\Events\JobQueueing;
use Illuminate\Queue\Queue as BaseQueue;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Moonrise\Runtime\Queue\LogicalQueueStamp;
use Moonrise\Runtime\Tests\Support\ProbeJob;
use Moonrise\Runtime\Tests\Support\Queue\RoutesQueues;
use Moonrise\Runtime\Tests\Support\Queue\SizedJob;
use Moonrise\Runtime\Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;

final class LogicalQueueStampTest extends TestCase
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
    public function a_routed_push_to_sqs_carries_its_logical_queue(): void
    {
        ProbeJob::dispatch()->onQueue('openai-chat');
        ProbeJob::dispatch()->onQueue('openai-chat')->delay(30);

        $this->assertSame(['openai-chat', 'openai-chat'], array_column($this->sqsPayloads(), LogicalQueueStamp::KEY));
    }

    #[Test]
    public function a_routed_push_to_redis_carries_its_logical_queue(): void
    {
        $this->requireRedis();

        ProbeJob::dispatch();

        $this->assertSame(['default'], array_column($this->redisPayloads('default'), LogicalQueueStamp::KEY));
    }

    #[Test]
    public function a_routed_push_to_the_database_carries_its_logical_queue(): void
    {
        ProbeJob::dispatch()->onQueue('reports');

        $this->assertSame(['reports'], array_column($this->databasePayloads('reports-db'), LogicalQueueStamp::KEY));
    }

    #[Test]
    public function every_job_of_a_routed_bulk_carries_it(): void
    {
        Queue::connection('moonrise')->bulk([new ProbeJob, new ProbeJob], '', 'reports');
        Queue::connection('moonrise')->bulk([new ProbeJob, new ProbeJob], '', 'openai-chat');

        $this->assertSame(['reports', 'reports'], array_column($this->databasePayloads('reports-db'), LogicalQueueStamp::KEY));
        $this->assertSame(['openai-chat', 'openai-chat'], array_column($this->sqsPayloads(), LogicalQueueStamp::KEY));
    }

    #[Test]
    public function a_push_that_bypasses_the_router_carries_none(): void
    {
        ProbeJob::dispatch()->onConnection('database')->onQueue('reports-db');

        $payloads = $this->databasePayloads('reports-db');
        $this->assertCount(1, $payloads);
        $this->assertArrayNotHasKey(LogicalQueueStamp::KEY, $payloads[0]);
    }

    #[Test]
    public function a_push_made_directly_while_a_routed_one_is_queueing_carries_none(): void
    {
        $pushedDirectly = false;
        Event::listen(JobQueueing::class, function () use (&$pushedDirectly): void {
            if (! $pushedDirectly) {
                $pushedDirectly = true;
                Queue::connection('database')->push(new SizedJob(1), '', 'reports-db');
            }
        });

        ProbeJob::dispatch()->onQueue('reports');

        $stamps = array_column(array_map(fn (array $payload): array => [$payload['displayName'], $payload[LogicalQueueStamp::KEY] ?? null], $this->databasePayloads('reports-db')), 1, 0);
        $this->assertSame([SizedJob::class => null, ProbeJob::class => 'reports'], $stamps);
    }

    #[Test]
    public function a_push_made_directly_during_a_routed_bulk_never_takes_one_of_its_stamps(): void
    {
        $pushedDirectly = false;
        Event::listen(JobQueueing::class, function () use (&$pushedDirectly): void {
            if (! $pushedDirectly) {
                $pushedDirectly = true;
                Queue::connection('sqs')->push(new SizedJob(1), '', 'moonrise-t-openai-chat');
            }
        });

        Queue::connection('moonrise')->bulk([new ProbeJob, (new ProbeJob)->afterCommit()], '', 'openai-chat');

        $stamps = array_map(fn (array $payload): array => [$payload['displayName'], $payload[LogicalQueueStamp::KEY] ?? null], $this->sqsPayloads());
        $this->assertEqualsCanonicalizing([[ProbeJob::class, 'openai-chat'], [ProbeJob::class, 'openai-chat'], [SizedJob::class, null]], $stamps);
    }

    #[Test]
    public function even_a_direct_push_of_the_same_job_class_during_a_routed_bulk_takes_none(): void
    {
        $pushedDirectly = false;
        Event::listen(JobQueueing::class, function () use (&$pushedDirectly): void {
            if (! $pushedDirectly) {
                $pushedDirectly = true;
                Queue::connection('sqs')->push(new ProbeJob, '', 'moonrise-t-openai-chat');
            }
        });

        Queue::connection('moonrise')->bulk([new ProbeJob, (new ProbeJob)->afterCommit()], '', 'openai-chat');

        $this->assertEqualsCanonicalizing(['openai-chat', 'openai-chat', null], array_map(fn (array $payload): ?string => $payload[LogicalQueueStamp::KEY] ?? null, $this->sqsPayloads()));
    }

    #[Test]
    public function string_jobs_in_a_routed_bulk_are_stamped_each_and_a_direct_push_meanwhile_is_not(): void
    {
        $pushedDirectly = false;
        Event::listen(JobQueueing::class, function () use (&$pushedDirectly): void {
            if (! $pushedDirectly) {
                $pushedDirectly = true;
                Queue::connection('sqs')->push('Report@audit', '', 'moonrise-t-openai-chat');
            }
        });

        Queue::connection('moonrise')->bulk(['Report@first', 'Report@second'], '', 'openai-chat');

        $stamps = array_column(array_map(fn (array $payload): array => [$payload['job'], $payload[LogicalQueueStamp::KEY] ?? null], $this->sqsPayloads()), 1, 0);
        ksort($stamps);
        $this->assertSame(['Report@audit' => null, 'Report@first' => 'openai-chat', 'Report@second' => 'openai-chat'], $stamps);
    }

    #[Test]
    public function a_routed_closure_is_stamped(): void
    {
        Queue::connection('moonrise')->push(function (): void {}, '', 'reports');

        $this->assertSame(['reports'], array_column($this->databasePayloads('reports-db'), LogicalQueueStamp::KEY));
    }

    #[Test]
    public function a_routed_payload_already_stamped_still_uses_its_stamp_up(): void
    {
        BaseQueue::createPayloadUsing(null);
        BaseQueue::createPayloadUsing(fn (?string $connection, ?string $queue, array $payload) => ($payload['job'] ?? null) === 'Report@first' ? [LogicalQueueStamp::KEY => 'preexisting'] : []);
        BaseQueue::createPayloadUsing(LogicalQueueStamp::forPayload(...));
        $pushedDirectly = false;
        Event::listen(JobQueueing::class, function () use (&$pushedDirectly): void {
            if (! $pushedDirectly) {
                $pushedDirectly = true;
                Queue::connection('sqs')->push('Report@audit', '', 'moonrise-t-openai-chat');
            }
        });

        Queue::connection('moonrise')->push('Report@first', '', 'openai-chat');

        $stamps = array_column(array_map(fn (array $payload): array => [$payload['job'], $payload[LogicalQueueStamp::KEY] ?? null], $this->sqsPayloads()), 1, 0);
        ksort($stamps);
        $this->assertSame(['Report@audit' => null, 'Report@first' => 'preexisting'], $stamps);
    }

    #[Test]
    public function an_existing_key_is_never_overwritten(): void
    {
        BaseQueue::createPayloadUsing(null);
        BaseQueue::createPayloadUsing(fn () => [LogicalQueueStamp::KEY => 'set-before']);
        BaseQueue::createPayloadUsing(LogicalQueueStamp::forPayload(...));

        ProbeJob::dispatch()->onQueue('reports');

        $this->assertSame(['set-before'], array_column($this->databasePayloads('reports-db'), LogicalQueueStamp::KEY));
    }
}
