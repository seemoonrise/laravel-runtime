<?php

// Unit tests for releasing a job back to SQS from a queue Lambda. Bref's SqsJob deletes the message before sending
// its replacement, so a failed send loses the job. Moonrise sends first and deletes only after the send succeeded,
// and refuses delays SQS cannot hold rather than running the job early.

namespace Moonrise\Runtime\Tests\Unit\Lambda;

use Aws\CommandInterface;
use Aws\Exception\AwsException;
use Aws\MockHandler;
use Aws\Result;
use Aws\Sqs\SqsClient;
use Illuminate\Container\Container;
use Moonrise\Runtime\Lambda\Exceptions\DelayTooLongForSqs;
use Moonrise\Runtime\Lambda\SqsJob;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class SqsJobReleaseTest extends TestCase
{
    private const string QUEUE_URL = 'https://sqs.us-east-2.amazonaws.com/424242424242/moonrise-m0-lambda-jobs';

    /** @var list<array{name: string, args: array<string, mixed>}> */
    private array $calls = [];

    #[Test]
    public function the_replacement_is_sent_before_the_original_is_deleted(): void
    {
        $job = $this->job(new MockHandler([new Result([]), new Result([])]));

        $job->release(30);

        $this->assertSame(['SendMessage', 'DeleteMessage'], array_column($this->calls, 'name'));
        $this->assertSame(30, $this->calls[0]['args']['DelaySeconds']);
        $this->assertSame(2, json_decode($this->calls[0]['args']['MessageBody'], true)['attempts']);
    }

    #[Test]
    public function when_the_send_fails_the_original_message_is_kept(): void
    {
        $failure = fn (CommandInterface $command) => new AwsException('Throttled', $command);
        $job = $this->job(new MockHandler([$failure]));

        try {
            $job->release(30);
            $this->fail('Expected the failed send to surface.');
        } catch (AwsException) {
        }

        $this->assertSame(['SendMessage'], array_column($this->calls, 'name'));
    }

    #[Test]
    public function a_delay_longer_than_sqs_can_hold_is_refused_without_touching_the_message(): void
    {
        $job = $this->job(new MockHandler([]));

        try {
            $job->release(1200);
            $this->fail('Expected the delay to be refused.');
        } catch (DelayTooLongForSqs) {
        }

        $this->assertSame([], $this->calls);
        $this->assertTrue($job->replacementFailed());
    }

    #[Test]
    public function a_failed_send_is_remembered_so_the_handler_keeps_the_message(): void
    {
        $failure = fn (CommandInterface $command) => new AwsException('Throttled', $command);
        $job = $this->job(new MockHandler([$failure]));

        try {
            $job->release(30);
        } catch (AwsException) {
        }

        $this->assertTrue($job->replacementFailed());
        $this->assertFalse($job->isDeleted());
    }

    #[Test]
    public function once_a_retry_was_refused_a_later_release_does_nothing(): void
    {
        $job = $this->job(new MockHandler([new Result([]), new Result([])]));

        try {
            $job->release(3600);
        } catch (DelayTooLongForSqs) {
        }

        $job->release(0);

        $this->assertSame([], $this->calls);
        $this->assertFalse($job->isReleased());
    }

    private function job(MockHandler $responses): SqsJob
    {
        $sqs = new SqsClient([
            'region' => 'us-east-2',
            'version' => 'latest',
            'credentials' => ['key' => 'test', 'secret' => 'test'],
            'handler' => function (CommandInterface $command, $request) use ($responses) {
                $this->calls[] = ['name' => $command->getName(), 'args' => $command->toArray()];

                return $responses($command, $request);
            },
        ]);

        return new SqsJob(new Container, $sqs, [
            'MessageId' => 'message-1',
            'ReceiptHandle' => 'receipt-1',
            'Body' => json_encode(['uuid' => 'job-1', 'job' => 'Illuminate\\Queue\\CallQueuedHandler@call', 'attempts' => 1]),
            'Attributes' => [],
        ], 'sqs', self::QUEUE_URL);
    }
}
