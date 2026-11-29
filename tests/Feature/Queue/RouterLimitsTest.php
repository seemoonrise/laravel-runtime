<?php

// Feature tests for the router's SQS limits, refused before any AWS call: a delay over 900 s (SQS's maximum; 900 s itself is sent), and a payload over 1 MiB (M5-D16) for push, pushRaw and bulk. A bulk with one job over either limit pushes nothing, so a batch is never half enqueued. Redis keeps no such limits.

namespace Moonrise\Runtime\Tests\Feature\Queue;

use Illuminate\Queue\Queue as BaseQueue;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Moonrise\Runtime\Lambda\Exceptions\DelayTooLongForSqs;
use Moonrise\Runtime\Queue\Exceptions\PayloadTooLargeForSqs;
use Moonrise\Runtime\Queue\SqsLimits;
use Moonrise\Runtime\Tests\Support\ProbeJob;
use Moonrise\Runtime\Tests\Support\Queue\DelayAttributeJob;
use Moonrise\Runtime\Tests\Support\Queue\RoutesQueues;
use Moonrise\Runtime\Tests\Support\Queue\SizedJob;
use Moonrise\Runtime\Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;

final class RouterLimitsTest extends TestCase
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
    public function a_delay_of_900_seconds_is_sent(): void
    {
        ProbeJob::dispatch()->onQueue('openai-chat')->delay(900);

        $this->assertSame(900, $this->sqsCalls[0]['args']['DelaySeconds']);
    }

    #[Test]
    public function a_delay_of_901_seconds_is_refused_before_any_call(): void
    {
        try {
            ProbeJob::dispatch()->onQueue('openai-chat')->delay(901);
            $this->fail('901 s is longer than SQS can hold a message.');
        } catch (DelayTooLongForSqs $refused) {
            $this->assertStringContainsString('901', $refused->getMessage());
        }

        $this->assertSame([], $this->sqsCalls);
    }

    #[Test]
    public function redis_keeps_no_delay_limit(): void
    {
        $this->requireRedis();

        ProbeJob::dispatch()->delay(3600);

        $this->assertSame(1, Redis::connection()->zcard('queues:default:delayed'));
    }

    #[Test]
    public function a_payload_at_the_limit_is_sent_and_one_byte_more_is_refused_naming_the_job(): void
    {
        $exactly = $this->blobFor(SqsLimits::MAX_PAYLOAD_BYTES);

        SizedJob::dispatch($exactly)->onQueue('openai-chat');
        $this->assertSame(SqsLimits::MAX_PAYLOAD_BYTES, strlen($this->sqsCalls[1]['args']['MessageBody']));

        try {
            SizedJob::dispatch($exactly + 1)->onQueue('openai-chat');
            $this->fail('1 MiB and 1 byte is more than SQS accepts.');
        } catch (PayloadTooLargeForSqs $refused) {
            $this->assertStringContainsString(SizedJob::class, $refused->getMessage());
            $this->assertStringContainsString((string) (SqsLimits::MAX_PAYLOAD_BYTES + 1), $refused->getMessage());
        }

        $this->assertCount(2, $this->sqsCalls, 'The oversized job was never sent.');
    }

    #[Test]
    public function a_raw_payload_over_the_limit_is_refused(): void
    {
        Queue::connection('moonrise')->pushRaw(str_repeat('a', SqsLimits::MAX_PAYLOAD_BYTES), 'openai-chat');

        $this->expectException(PayloadTooLargeForSqs::class);

        try {
            Queue::connection('moonrise')->pushRaw(str_repeat('a', SqsLimits::MAX_PAYLOAD_BYTES + 1), 'openai-chat');
        } finally {
            $this->assertCount(1, $this->sqsCalls);
        }
    }

    #[Test]
    public function a_bulk_with_one_job_over_the_limit_pushes_nothing(): void
    {
        $this->expectException(PayloadTooLargeForSqs::class);

        try {
            Queue::connection('moonrise')->bulk([new SizedJob(10), new SizedJob(SqsLimits::MAX_PAYLOAD_BYTES)], '', 'openai-chat');
        } finally {
            $this->assertSame([], $this->sqsCalls);
        }
    }

    #[Test]
    public function a_bulk_with_one_delay_too_long_pushes_nothing(): void
    {
        $this->expectException(DelayTooLongForSqs::class);

        try {
            Queue::connection('moonrise')->bulk([new ProbeJob, (new ProbeJob)->delay(901)], '', 'openai-chat');
        } finally {
            $this->assertSame([], $this->sqsCalls);
        }
    }

    #[Test]
    public function a_bulk_is_measured_as_sqs_will_see_it_including_what_payload_hooks_add_for_sqs(): void
    {
        $underWithoutPadding = $this->blobFor(SqsLimits::MAX_PAYLOAD_BYTES - 100);
        BaseQueue::createPayloadUsing(fn (?string $connection) => $connection === 'sqs' ? ['padding' => str_repeat('p', 200)] : []);
        $this->sqsCalls = [];

        $this->expectException(PayloadTooLargeForSqs::class);

        try {
            Queue::connection('moonrise')->bulk([new SizedJob(10), (new SizedJob($underWithoutPadding))->afterCommit()], '', 'openai-chat');
        } finally {
            $this->assertSame([], $this->sqsCalls, 'Not even the first job was sent.');
        }
    }

    #[Test]
    public function a_bulk_follows_laravel_13s_delay_attribute(): void
    {
        $this->requireQueueAttributes();

        $this->expectException(DelayTooLongForSqs::class);

        try {
            Queue::connection('moonrise')->bulk([new ProbeJob, new DelayAttributeJob], '', 'openai-chat');
        } finally {
            $this->assertSame([], $this->sqsCalls);
        }
    }

    /** The blob size that makes a SizedJob's routed payload exactly $bytes long, measured with one dispatch. */
    private function blobFor(int $bytes): int
    {
        $probe = 1_000_000;
        SizedJob::dispatch($probe)->onQueue('openai-chat');

        return $probe + $bytes - strlen($this->sqsCalls[0]['args']['MessageBody']);
    }
}
