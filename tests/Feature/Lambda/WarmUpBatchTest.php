<?php

// Feature test for M4's warm-up of a queue function (an empty SQS batch, M4-D2): the handler answers it with no failures and touches no queue, so warming never needs the queue connection or SQS.

namespace Moonrise\Runtime\Tests\Feature\Lambda;

use Bref\Context\Context;
use LogicException;
use Moonrise\Runtime\Lambda\QueueHandler;
use Moonrise\Runtime\Tests\Support\Lambda\HandlesSqsBatches;
use Moonrise\Runtime\Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;

final class WarmUpBatchTest extends TestCase
{
    use HandlesSqsBatches;

    protected function setUp(): void
    {
        $this->setUpLambda();
    }

    #[Test]
    public function an_empty_batch_returns_no_failures_without_resolving_the_queue_connection(): void
    {
        $this->app['queue']->extend('sqs', fn () => throw new LogicException('The warm-up resolved the queue connection.'));

        $handler = $this->app->make(QueueHandler::class);
        $result = $handler->handle(['Records' => []], new Context('warm-1', (int) (microtime(true) * 1000) + 60_000, 'arn:aws:lambda:us-east-2:424242424242:function:moonrise-m0-queue', 'trace-1'));

        $this->assertNull($result);
    }
}
