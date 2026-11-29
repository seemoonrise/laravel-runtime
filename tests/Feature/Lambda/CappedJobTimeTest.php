<?php

// Feature tests for M5-D4's capped job time on Lambda: a job may not run past its invocation, whatever its own $timeout says (Laravel prefers the job's, and Bref leaves 1 ms). The alarm fires at the smaller of the job's timeout and the remaining time minus a margin (10 s, moonrise.lambda.job_time_margin_seconds); Laravel's timeout path then fails the job if it should, the record is settled, and only then does the process stop. An invocation with no time left never starts a job.

namespace Moonrise\Runtime\Tests\Feature\Lambda;

use Moonrise\Runtime\Lambda\Worker;
use Moonrise\Runtime\Logging\LogLine;
use Moonrise\Runtime\Tests\Support\Lambda\HandlesSqsBatches;
use Moonrise\Runtime\Tests\Support\Lambda\RecordingJobHandler;
use Moonrise\Runtime\Tests\Support\Lambda\SleepingJobHandler;
use Moonrise\Runtime\Tests\TestCase;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\Test;

#[RequiresPhpExtension('pcntl')]
final class CappedJobTimeTest extends TestCase
{
    use HandlesSqsBatches;

    /** @var array{status: int, operations: list<string>, failed: int, after: float, lines: string}|null what had happened when the process would have stopped */
    private ?array $stopped = null;

    /** @var resource */
    private $lines;

    protected function setUp(): void
    {
        $this->setUpLambda();
        SleepingJobHandler::$letGo = false;
        RecordingJobHandler::$runs = 0;
        $this->lines = fopen('php://memory', 'w+');
        $this->app->instance(LogLine::class, new LogLine($this->lines));
        $started = microtime(true);
        Worker::$stopUsing = function (int $status) use ($started): void {
            rewind($this->lines);
            $this->stopped = ['status' => $status, 'operations' => $this->sqsOperations(), 'failed' => $this->failedJobCount(), 'after' => microtime(true) - $started, 'lines' => (string) stream_get_contents($this->lines)];
            SleepingJobHandler::$letGo = true;
        };
    }

    protected function tearDown(): void
    {
        Worker::$stopUsing = null;
        pcntl_alarm(0);

        parent::tearDown();
    }

    #[Test]
    public function a_job_whose_timeout_outlasts_the_invocation_is_failed_and_settled_before_the_invocation_ends(): void
    {
        $this->handle([$this->record('m-1', SleepingJobHandler::class, payload: ['timeout' => 3600, 'failOnTimeout' => true])], remainingMs: 11_500);

        $this->assertNotNull($this->stopped, 'The alarm fired.');
        $this->assertSame(1, $this->stopped['status']);
        $this->assertLessThan(3.0, $this->stopped['after'], 'At the remaining time minus the margin (1 s), not at the job\'s 3,600 s.');
        $this->assertSame(1, $this->stopped['failed'], 'Recorded before the process stops.');
        $this->assertSame(['DeleteMessage'], $this->stopped['operations'], 'Settled before the process stops.');
        $this->assertStringContainsString('"moonrise":"job-attempt-finished"', $this->stopped['lines'], 'Its attempt is counted before the exit skips Laravel\'s own JobAttempted.');
        $this->assertStringContainsString('"outcome":"failed"', $this->stopped['lines']);
    }

    #[Test]
    public function a_timed_out_job_with_tries_left_is_left_for_sqs_to_deliver_again(): void
    {
        $this->handle([$this->record('m-1', SleepingJobHandler::class, payload: ['timeout' => 3600, 'maxTries' => 3])], remainingMs: 11_500);

        $this->assertNotNull($this->stopped);
        $this->assertSame(0, $this->stopped['failed']);
        $this->assertSame([], $this->stopped['operations'], 'Its next delivery counts this attempt (receives).');
        $this->assertStringNotContainsString('job-attempt-finished', $this->stopped['lines'], 'Cut short, not done: a start without an end, as on containers.');
    }

    #[Test]
    public function an_invocation_with_no_time_left_never_starts_a_job(): void
    {
        $result = $this->handle([$this->record('m-1', RecordingJobHandler::class)], remainingMs: 9_000);

        $this->assertSame(0, RecordingJobHandler::$runs);
        $this->assertSame(['batchItemFailures' => [['itemIdentifier' => 'm-1']]], $result);
        $this->assertSame([], $this->sqsOperations());
    }
}
