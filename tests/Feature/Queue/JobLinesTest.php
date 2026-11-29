<?php

// Feature tests for JobLines: a worker task logs one line when a job attempt starts (JobProcessing) and one when it
// ends (JobAttempted, which fires last, after any release or failure), so the control plane can list in-flight
// attempts per task (Task 14's protection clear). Never the payload.

namespace Moonrise\Runtime\Tests\Feature\Queue;

use Carbon\CarbonImmutable;
use Illuminate\Queue\Events\JobAttempted;
use Illuminate\Queue\Events\JobProcessing;
use Moonrise\Runtime\Logging\LogLine;
use Moonrise\Runtime\Queue\JobLines;
use Moonrise\Runtime\Tests\Support\Drain\FixedTaskIdentity;
use Moonrise\Runtime\Tests\Support\Queue\PayloadJob;
use Moonrise\Runtime\Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;

final class JobLinesTest extends TestCase
{
    private const string CANARY = 'canary-4c2e8a6b1d9f';

    /** @var resource */
    private $stream;

    protected function setUp(): void
    {
        parent::setUp();

        $this->stream = fopen('php://memory', 'w+');
    }

    #[Test]
    public function an_attempt_logs_a_start_line_with_who_what_and_where(): void
    {
        $job = $this->job();

        $this->lines()->started(new JobProcessing('redis', $job));

        $this->assertSame([[
            'moonrise' => 'job-attempt-started',
            'uuid' => '9b1f3c2e-0000-4000-8000-000000000001',
            'attempt' => 1,
            'job' => 'App\\Jobs\\SleepUntilJob',
            'connection' => 'redis',
            'queue' => 'thumbnails',
            'release' => 42,
            'task' => (new FixedTaskIdentity)->arn,
        ]], $this->written());
    }

    #[Test]
    public function a_finished_attempt_says_how_it_ended(): void
    {
        $succeeded = $this->job();
        $released = $this->job();
        $released->release(10);
        $failed = $this->job();
        $failed->markAsFailed();

        $this->lines()->finished($this->attempted($succeeded, exception: false));
        $this->lines()->finished($this->attempted($released, exception: true));
        $this->lines()->finished($this->attempted($failed, exception: true));

        $endings = array_map(fn (array $line) => [$line['moonrise'], $line['outcome'], $line['exception']], $this->written());
        $this->assertSame([
            ['job-attempt-finished', 'done', false],
            ['job-attempt-finished', 'released', true],
            ['job-attempt-finished', 'failed', true],
        ], $endings);
    }

    #[Test]
    public function the_payload_is_never_logged(): void
    {
        $job = $this->job();

        $this->lines()->started(new JobProcessing('redis', $job));
        $this->lines()->finished($this->attempted($job, exception: false));

        rewind($this->stream);
        $this->assertStringNotContainsString(self::CANARY, (string) stream_get_contents($this->stream));
    }

    #[Test]
    public function a_delivery_failed_before_running_has_no_start_line_and_its_end_says_it_never_ran(): void
    {
        $lines = $this->lines();
        $job = $this->job(['maxTries' => 2], attempts: 3);
        $job->markAsFailed();

        $lines->started(new JobProcessing('redis', $job));
        $lines->finished($this->attempted($job, exception: true));

        $written = $this->written();
        $this->assertSame(['job-attempt-finished'], array_column($written, 'moonrise'));
        $this->assertSame(['failed', false, 3], [$written[0]['outcome'], $written[0]['ran'], $written[0]['attempt']]);
    }

    #[Test]
    public function every_other_attempt_is_logged_as_before_with_no_ran_field(): void
    {
        $lines = $this->lines();
        $last = $this->job(['maxTries' => 2], attempts: 2);
        $last->markAsFailed();
        $unlimited = $this->job(['maxTries' => 0], attempts: 9);

        foreach ([$last, $unlimited] as $job) {
            $lines->started(new JobProcessing('redis', $job));
            $lines->finished($this->attempted($job, exception: true));
        }

        $this->assertSame(['job-attempt-started', 'job-attempt-finished', 'job-attempt-started', 'job-attempt-finished'], array_column($this->written(), 'moonrise'));
        foreach ($this->written() as $line) {
            $this->assertArrayNotHasKey('ran', $line);
        }
    }

    #[Test]
    public function without_tries_of_its_own_the_workers_tries_decide(): void
    {
        $lines = new JobLines(new LogLine($this->stream), new FixedTaskIdentity, release: 42, workerMaxTries: 1);
        $job = $this->job(attempts: 2);
        $job->markAsFailed();

        $lines->started(new JobProcessing('redis', $job));
        $lines->finished($this->attempted($job, exception: true));

        $this->assertSame([['job-attempt-finished', false]], array_map(fn (array $line): array => [$line['moonrise'], $line['ran']], $this->written()));
    }

    #[Test]
    public function with_no_tries_known_the_attempt_is_logged_as_before(): void
    {
        $job = $this->job(attempts: 7);

        $this->lines()->started(new JobProcessing('redis', $job));

        $this->assertSame(['job-attempt-started'], array_column($this->written(), 'moonrise'));
    }

    #[Test]
    public function past_its_retry_until_a_delivery_never_runs_but_one_that_started_in_time_did(): void
    {
        $lines = $this->lines();
        $expired = $this->job(['retryUntil' => now()->subSecond()->getTimestamp()], attempts: 1);
        $expired->markAsFailed();
        $inTime = $this->job(['uuid' => '9b1f3c2e-0000-4000-8000-000000000002', 'retryUntil' => now()->addMinute()->getTimestamp()], attempts: 1);
        $inTime->markAsFailed();

        $lines->started(new JobProcessing('redis', $expired));
        $lines->finished($this->attempted($expired, exception: true));
        $lines->started(new JobProcessing('redis', $inTime));
        $this->travel(2)->minutes();
        $lines->finished($this->attempted($inTime, exception: true));

        $this->assertSame([['job-attempt-finished', false], ['job-attempt-started', null], ['job-attempt-finished', null]], array_map(fn (array $line): array => [$line['moonrise'], $line['ran'] ?? null], $this->written()));
    }

    #[Test]
    public function when_the_handler_marks_runs_a_class_jobs_start_line_waits_until_it_runs(): void
    {
        $lines = $this->markedLines();
        $job = $this->job();

        $lines->started(new JobProcessing('redis', $job));
        $this->assertSame([], $this->written());

        $lines->running($job);
        $lines->finished($this->attempted($job, exception: false));

        $this->assertSame([['job-attempt-started', 'redis', null], ['job-attempt-finished', 'redis', null]], array_map(fn (array $line): array => [$line['moonrise'], $line['connection'], $line['ran'] ?? null], $this->written()));
    }

    #[Test]
    public function when_the_handler_marks_runs_a_class_job_it_never_reached_says_it_never_ran(): void
    {
        $lines = $this->markedLines();
        // Unlimited tries: only Laravel's own check (here, one the prediction cannot see) stopped it.
        $job = $this->job(['maxTries' => 0], attempts: 5);

        $lines->started(new JobProcessing('redis', $job));
        $lines->finished($this->attempted($job, exception: true));

        $this->assertSame([['job-attempt-finished', false]], array_map(fn (array $line): array => [$line['moonrise'], $line['ran'] ?? null], $this->written()));
    }

    #[Test]
    public function when_the_handler_marks_runs_a_job_with_a_handler_of_its_own_is_still_predicted(): void
    {
        $lines = $this->markedLines();
        $runs = $this->job(['job' => 'App\\Queue\\RawHandler@fire', 'maxTries' => 2], attempts: 2);
        $failsFirst = $this->job(['job' => 'App\\Queue\\RawHandler@fire', 'uuid' => 'u-2', 'maxTries' => 2], attempts: 3);

        $lines->started(new JobProcessing('redis', $runs));
        $lines->finished($this->attempted($runs, exception: false));
        $lines->started(new JobProcessing('redis', $failsFirst));
        $lines->finished($this->attempted($failsFirst, exception: true));

        $this->assertSame([['job-attempt-started', null], ['job-attempt-finished', null], ['job-attempt-finished', false]], array_map(fn (array $line): array => [$line['moonrise'], $line['ran'] ?? null], $this->written()));
    }

    #[Test]
    public function a_run_marked_for_a_delivery_that_never_waited_writes_nothing(): void
    {
        $lines = $this->markedLines();

        $lines->running($this->job());

        $this->assertSame([], $this->written());
    }

    #[Test]
    public function the_end_line_of_an_attempt_that_ran_says_how_long_it_ran(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-27 09:00:00'));
        $lines = $this->lines();
        $job = $this->job();

        $lines->started(new JobProcessing('redis', $job));
        $this->travel(2500)->milliseconds();
        $lines->finished($this->attempted($job, exception: false));

        $this->assertSame(2500, $this->written()[1]['durationMs']);
    }

    #[Test]
    public function when_the_handler_marks_runs_the_time_counts_from_when_it_ran(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-27 09:00:00'));
        $lines = $this->markedLines();
        $job = $this->job();

        $lines->started(new JobProcessing('redis', $job));
        $this->travel(5)->seconds();
        $lines->running($job);
        $this->travel(1)->seconds();
        $lines->finished($this->attempted($job, exception: false));

        $this->assertSame(1000, $this->written()[1]['durationMs']);
    }

    #[Test]
    public function a_delivery_that_never_ran_has_no_duration(): void
    {
        $lines = $this->markedLines();
        $job = $this->job();

        $lines->started(new JobProcessing('redis', $job));
        $lines->finished($this->attempted($job, exception: true));

        $this->assertArrayNotHasKey('durationMs', $this->written()[0]);
    }

    private function markedLines(): JobLines
    {
        return new JobLines(new LogLine($this->stream), new FixedTaskIdentity, release: 42, handlerMarksRuns: true);
    }

    private function lines(): JobLines
    {
        return new JobLines(new LogLine($this->stream), new FixedTaskIdentity, release: 42);
    }

    /** @param array<string, mixed> $payload */
    private function job(array $payload = [], int $attempts = 1): PayloadJob
    {
        $payload = json_encode([
            'uuid' => '9b1f3c2e-0000-4000-8000-000000000001',
            'displayName' => 'App\\Jobs\\SleepUntilJob',
            'job' => 'Illuminate\\Queue\\CallQueuedHandler@call',
            'data' => ['command' => 'O:21:"App\\Jobs\\SleepUntilJob":1:{s:6:"secret";s:19:"'.self::CANARY.'";}'],
            'attempts' => 0,
            ...$payload,
        ]);

        return new PayloadJob($this->app, $payload, 'redis', 'thumbnails', $attempts);
    }

    private function attempted(PayloadJob $job, bool $exception): JobAttempted
    {
        $thrown = $exception ? new \RuntimeException('boom') : null;
        $reflection = new \ReflectionParameter([JobAttempted::class, '__construct'], 2);

        return new JobAttempted('redis', $job, $reflection->getName() === 'exceptionOccurred' ? $exception : $thrown);
    }

    /** @return list<array<string, mixed>> */
    private function written(): array
    {
        rewind($this->stream);
        $lines = array_filter(explode("\n", (string) stream_get_contents($this->stream)));

        return array_values(array_map(fn (string $line) => json_decode($line, true), $lines));
    }
}
