<?php

// Feature tests for the queue Lambda's worker options: tries and backoff come from MOONRISE_QUEUE_WORK_OPTIONS when the compiler writes it (without it, Bref's 3 tries and no backoff stay); sleep and memory have no meaning on Lambda (SQS hands it batches; memory is the function's), so either one stops the cold start with a message naming it.

namespace Moonrise\Runtime\Tests\Feature\Lambda;

use InvalidArgumentException;
use Moonrise\Runtime\Lambda\QueueHandler;
use Moonrise\Runtime\Tests\Support\Lambda\HandlesSqsBatches;
use Moonrise\Runtime\Tests\Support\Lambda\ThrowingJobHandler;
use Moonrise\Runtime\Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;

final class LambdaWorkOptionsTest extends TestCase
{
    use HandlesSqsBatches;

    protected function setUp(): void
    {
        $this->setUpLambda();
    }

    #[Test]
    public function tries_come_from_the_options(): void
    {
        config()->set('moonrise.worker.queue_work_options', '{"tries": 1}');

        $result = $this->handle([$this->record('m-1', ThrowingJobHandler::class, payload: ['maxTries' => null])]);

        $this->assertNull($result);
        $this->assertSame(1, $this->failedJobCount(), 'Its one try was used.');
        $this->assertSame(['DeleteMessage'], $this->sqsOperations());
    }

    #[Test]
    public function backoff_comes_from_the_options(): void
    {
        config()->set('moonrise.worker.queue_work_options', '{"tries": 5, "backoff": 7}');

        $this->handle([$this->record('m-1', ThrowingJobHandler::class, payload: ['maxTries' => null])]);

        $this->assertSame(['SendMessage', 'DeleteMessage'], $this->sqsOperations());
        $this->assertSame(7, $this->sqsCalls[0]['args']['DelaySeconds']);
    }

    #[Test]
    public function an_sqs_connection_with_overflow_storage_stops_the_cold_start(): void
    {
        config()->set('queue.connections.sqs.overflow', ['enabled' => true, 'store' => 'array']);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('overflow');

        $this->app->make(QueueHandler::class);
    }

    #[Test]
    #[TestWith(['sleep', '{"sleep": 3}'])]
    #[TestWith(['memory', '{"memory": 256}'])]
    public function an_option_lambda_cannot_use_stops_the_cold_start(string $option, string $options): void
    {
        config()->set('moonrise.worker.queue_work_options', $options);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($option);

        $this->app->make(QueueHandler::class);
    }
}
