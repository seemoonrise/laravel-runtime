<?php

// Feature test for M5-D6's retry identity through the queue Lambda: a failure Lambda recorded (under its queue URL) is retried with a new generation, by `moonrise:failed-jobs retry` and by Laravel's own `queue:retry`; when the retried message fails on Lambda before the retry's forget, its own failure replaces the row and the forget leaves it.

namespace Moonrise\Runtime\Tests\Feature\Lambda;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Moonrise\Runtime\Queue\GenerationAwareFailedJobProvider;
use Moonrise\Runtime\Tests\Support\Lambda\HandlesSqsBatches;
use Moonrise\Runtime\Tests\Support\Lambda\ThrowingJobHandler;
use Moonrise\Runtime\Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;

final class LambdaRetryIdentityTest extends TestCase
{
    use HandlesSqsBatches;

    protected function setUp(): void
    {
        $this->setUpLambda();
    }

    protected function tearDown(): void
    {
        GenerationAwareFailedJobProvider::$betweenRetryPushAndForget = null;
        $this->tearDownLambda();
    }

    #[Test]
    #[TestWith(['moonrise:failed-jobs'])]
    #[TestWith(['queue:retry'])]
    public function a_retried_message_failing_on_lambda_before_the_forget_keeps_its_own_failure(string $command): void
    {
        $this->handle([$this->record('m-1', ThrowingJobHandler::class, payload: ['maxTries' => 1])]);
        $this->assertSame(1, DB::table('failed_jobs')->count());

        GenerationAwareFailedJobProvider::$betweenRetryPushAndForget = function (): void {
            $retried = end($this->sqsCalls)['args']['MessageBody'];
            $this->handle([[...$this->record('m-2', ThrowingJobHandler::class), 'body' => $retried, 'md5OfBody' => md5($retried)]]);
        };

        $this->assertSame(0, $command === 'queue:retry'
            ? Artisan::call('queue:retry', ['id' => ['uuid-m-1']])
            : Artisan::call('moonrise:failed-jobs', ['action' => 'retry', 'uuids' => ['uuid-m-1'], '--json' => true]));

        $rows = DB::table('failed_jobs')->get();
        $this->assertCount(1, $rows);
        $this->assertNotNull(GenerationAwareFailedJobProvider::generationOf($rows[0]->payload));
        $this->assertSame('https://sqs.us-east-2.amazonaws.com/424242424242/moonrise-m0-lambda-jobs', $this->sqsCalls[1]['args']['QueueUrl'], 'The retry went back to the queue Lambda recorded.');
    }
}
