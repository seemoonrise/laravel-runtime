<?php

// Feature tests for M5-D4's attempt count on Lambda: a job's attempts are its payload's count plus SQS's receive count, so a crash or a timeout (which never reaches a retry) still counts; a job past its tries is failed by Laravel before it runs; and a retry carries the whole count forward, never just one more.

namespace Moonrise\Runtime\Tests\Feature\Lambda;

use Aws\Sqs\SqsClient;
use Moonrise\Runtime\Lambda\SqsJob;
use Moonrise\Runtime\Tests\Support\Lambda\FlakyJobHandler;
use Moonrise\Runtime\Tests\Support\Lambda\HandlesSqsBatches;
use Moonrise\Runtime\Tests\Support\Lambda\RecordingJobHandler;
use Moonrise\Runtime\Tests\Support\Lambda\ThrowingJobHandler;
use Moonrise\Runtime\Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;

final class LambdaAttemptsTest extends TestCase
{
    use HandlesSqsBatches;

    protected function setUp(): void
    {
        $this->setUpLambda();
        RecordingJobHandler::$runs = 0;
        FlakyJobHandler::$attempts = [];
    }

    #[Test]
    public function attempts_are_the_payloads_count_plus_sqs_receives(): void
    {
        $this->assertSame(4, $this->job($this->record('m-1', RecordingJobHandler::class, receives: 3, payload: ['attempts' => 1]))->attempts());
        $this->assertSame(1, $this->job($this->record('m-1', RecordingJobHandler::class, receives: 1))->attempts());
    }

    #[Test]
    public function a_job_past_its_tries_is_failed_before_it_runs_and_recorded(): void
    {
        $result = $this->handle([$this->record('m-1', RecordingJobHandler::class, receives: 3, payload: ['attempts' => 1, 'maxTries' => 3])]);

        $this->assertNull($result);
        $this->assertSame(0, RecordingJobHandler::$runs, 'Laravel\'s max-attempts check fails it first.');
        $this->assertSame(1, $this->failedJobCount());
        $this->assertSame(['DeleteMessage'], $this->sqsOperations(), 'Deleted once the failure was recorded.');
    }

    #[Test]
    public function a_job_that_fails_twice_then_succeeds_is_resent_twice_with_its_backoff(): void
    {
        $this->handle([$this->record('m-1', FlakyJobHandler::class, payload: ['maxTries' => 5, 'backoff' => 10])]);
        $this->handle([$this->redelivered('m-2', $this->resentPayloads()[0])]);
        $this->handle([$this->redelivered('m-3', $this->resentPayloads()[1])]);

        $this->assertSame([1, 2, 3], FlakyJobHandler::$attempts);
        $this->assertSame(['SendMessage', 'DeleteMessage', 'SendMessage', 'DeleteMessage', 'DeleteMessage'], $this->sqsOperations());
        $this->assertSame([10, 10], array_column(array_column(array_filter($this->sqsCalls, fn (array $call): bool => $call['name'] === 'SendMessage'), 'args'), 'DelaySeconds'));
    }

    #[Test]
    public function a_retry_carries_every_counted_attempt_forward(): void
    {
        $this->handle([$this->record('m-1', ThrowingJobHandler::class, receives: 3, payload: ['maxTries' => 10])]);
        $this->handle([$this->redelivered('m-2', $this->resentPayloads()[0])]);

        $this->assertSame([3, 4], array_column($this->resentPayloads(), 'attempts'), 'Two crashes and a release are three, and the next delivery is the fourth.');
    }

    /** @param array<string, mixed> $body */
    private function redelivered(string $messageId, array $body): array
    {
        return [...$this->record($messageId, RecordingJobHandler::class), 'body' => json_encode($body), 'md5OfBody' => md5(json_encode($body))];
    }

    /** @param array<string, mixed> $record */
    private function job(array $record): SqsJob
    {
        $message = ['MessageId' => $record['messageId'], 'ReceiptHandle' => $record['receiptHandle'], 'Body' => $record['body'], 'Attributes' => $record['attributes'], 'MessageAttributes' => []];

        return new SqsJob($this->app, new SqsClient(['region' => 'us-east-2', 'version' => 'latest', 'credentials' => ['key' => 'k', 'secret' => 's']]), $message, 'sqs', 'https://sqs.us-east-2.amazonaws.com/424242424242/moonrise-m0-lambda-jobs');
    }
}
