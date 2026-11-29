<?php

// Feature tests for Moonrise's queue Lambda handler, driven through handle() as Lambda calls it. Laravel's worker
// swallows a failed retry send, so the handler itself must keep that message: no delete, and a batch-item failure
// so the event source mapping leaves it in SQS (the mapping needs ReportBatchItemFailures enabled).

namespace Moonrise\Runtime\Tests\Feature\Lambda;

use Aws\CommandInterface;
use Aws\Exception\AwsException;
use Aws\Result;
use Aws\Sqs\SqsClient;
use Bref\Context\Context;
use Bref\LaravelBridge\BrefServiceProvider;
use GuzzleHttp\Promise\Create;
use Illuminate\Support\Facades\Exceptions;
use Moonrise\Runtime\Lambda\QueueHandler;
use Moonrise\Runtime\MoonriseServiceProvider;
use Moonrise\Runtime\Tests\Support\Lambda\ReleasingLateJobHandler;
use Moonrise\Runtime\Tests\Support\Lambda\SucceedingJobHandler;
use Moonrise\Runtime\Tests\Support\Lambda\ThrowingJobHandler;
use Moonrise\Runtime\Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;
use ReflectionProperty;

final class QueueHandlerRetryTest extends TestCase
{
    /** @var list<string> */
    private array $calls = [];

    /** @var list<string> SQS operations that fail. */
    private array $failing = [];

    protected function setUp(): void
    {
        $_SERVER['LAMBDA_TASK_ROOT'] = '/var/task';

        parent::setUp();

        Exceptions::fake();
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        unset($_SERVER['LAMBDA_TASK_ROOT']);
    }

    protected function getPackageProviders($app): array
    {
        return [MoonriseServiceProvider::class, BrefServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('queue.default', 'sqs');
        $app['config']->set('queue.connections.sqs', [
            'driver' => 'sqs', 'key' => 'test', 'secret' => 'test', 'region' => 'us-east-2',
            'prefix' => 'https://sqs.us-east-2.amazonaws.com/424242424242', 'queue' => 'moonrise-m0-lambda-jobs',
        ]);
    }

    #[Test]
    public function a_job_that_succeeds_is_deleted(): void
    {
        $result = $this->handle([$this->record('m-1', SucceedingJobHandler::class)]);

        $this->assertNull($result);
        $this->assertSame(['DeleteMessage'], $this->calls);
    }

    #[Test]
    public function a_retry_that_was_resent_deletes_the_original_once(): void
    {
        $result = $this->handle([$this->record('m-1', ThrowingJobHandler::class)]);

        $this->assertNull($result);
        $this->assertSame(['SendMessage', 'DeleteMessage'], $this->calls);
    }

    #[Test]
    public function a_retry_that_could_not_be_resent_keeps_the_original_message(): void
    {
        $this->failing = ['SendMessage'];

        $result = $this->handle([$this->record('m-1', ThrowingJobHandler::class)]);

        $this->assertSame(['SendMessage'], $this->calls);
        $this->assertSame(['batchItemFailures' => [['itemIdentifier' => 'm-1']]], $result);
    }

    #[Test]
    public function a_retry_delay_sqs_cannot_hold_is_refused_and_the_message_kept(): void
    {
        $result = $this->handle([$this->record('m-1', ThrowingJobHandler::class, backoff: 3600)]);

        $this->assertSame([], $this->calls);
        $this->assertSame(['batchItemFailures' => [['itemIdentifier' => 'm-1']]], $result);
    }

    #[Test]
    public function a_job_that_asks_to_wait_longer_than_sqs_allows_is_not_run_early(): void
    {
        $result = $this->handle([$this->record('m-1', ReleasingLateJobHandler::class)]);

        $this->assertSame([], $this->calls, 'The worker\'s fallback release must not re-send it with no delay.');
        $this->assertSame(['batchItemFailures' => [['itemIdentifier' => 'm-1']]], $result);
    }

    #[Test]
    public function fifo_queues_are_refused_because_retries_would_break_their_order(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('FIFO');

        try {
            $this->handle([$this->record('m-1', SucceedingJobHandler::class, queueName: 'moonrise-m0-orders.fifo')]);
        } finally {
            $this->assertSame([], $this->calls);
        }
    }

    #[Test]
    public function only_the_record_that_failed_is_reported_from_a_batch(): void
    {
        $this->failing = ['SendMessage'];

        $result = $this->handle([
            $this->record('m-1', SucceedingJobHandler::class),
            $this->record('m-2', ThrowingJobHandler::class),
        ]);

        $this->assertSame(['DeleteMessage', 'SendMessage'], $this->calls);
        $this->assertSame(['batchItemFailures' => [['itemIdentifier' => 'm-2']]], $result);
    }

    /** @param list<array<string, mixed>> $records */
    private function handle(array $records): ?array
    {
        $handler = $this->app->make(QueueHandler::class);
        (new ReflectionProperty($handler, 'sqs'))->setValue($handler, $this->recordingSqsClient());

        $deadlineMs = (int) (microtime(true) * 1000) + 60_000;

        return $handler->handle(['Records' => $records], new Context('request-1', $deadlineMs, 'arn:aws:lambda:us-east-2:424242424242:function:moonrise-m0-queue', 'trace-1'));
    }

    private function recordingSqsClient(): SqsClient
    {
        return new SqsClient([
            'region' => 'us-east-2',
            'version' => 'latest',
            'credentials' => ['key' => 'test', 'secret' => 'test'],
            'handler' => function (CommandInterface $command) {
                $this->calls[] = $command->getName();

                if (in_array($command->getName(), $this->failing, true)) {
                    return Create::rejectionFor(new AwsException('Throttled', $command));
                }

                return Create::promiseFor(new Result([]));
            },
        ]);
    }

    /** @return array<string, mixed> */
    private function record(string $messageId, string $handlerClass, ?int $backoff = null, string $queueName = 'moonrise-m0-lambda-jobs'): array
    {
        $payload = ['uuid' => $messageId, 'displayName' => $handlerClass, 'job' => $handlerClass.'@fire', 'maxTries' => 3, 'attempts' => 0, 'data' => []];

        if ($backoff !== null) {
            $payload['backoff'] = $backoff;
        }

        return [
            'messageId' => $messageId,
            'receiptHandle' => "receipt-{$messageId}",
            'body' => json_encode($payload),
            'attributes' => ['ApproximateReceiveCount' => '1', 'SentTimestamp' => '1792651800000', 'SenderId' => 'x', 'ApproximateFirstReceiveTimestamp' => '1792651800000'],
            'messageAttributes' => [],
            'md5OfBody' => md5(json_encode($payload)),
            'eventSource' => 'aws:sqs',
            'eventSourceARN' => "arn:aws:sqs:us-east-2:424242424242:{$queueName}",
            'awsRegion' => 'us-east-2',
        ];
    }
}
