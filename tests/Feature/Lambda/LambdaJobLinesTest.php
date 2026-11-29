<?php

// Feature tests for job lines on Lambda: a start and an end line per attempt, as on containers, with task = the function and its version, request = the invocation's id, and queue = the logical queue the payload was stamped with (an SQS URL otherwise). Never the payload.

namespace Moonrise\Runtime\Tests\Feature\Lambda;

use Illuminate\Queue\CallQueuedHandler;
use Moonrise\Runtime\Logging\LogLine;
use Moonrise\Runtime\Tests\Support\Lambda\HandlesSqsBatches;
use Moonrise\Runtime\Tests\Support\Lambda\SucceedingJobHandler;
use Moonrise\Runtime\Tests\Support\Queue\TwoTriesJob;
use Moonrise\Runtime\Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;

final class LambdaJobLinesTest extends TestCase
{
    use HandlesSqsBatches;

    /** @var resource */
    private $stream;

    protected function setUp(): void
    {
        $this->setUpLambda();
        $this->stream = fopen('php://memory', 'w+');
        $this->app->instance(LogLine::class, new LogLine($this->stream));
        config()->set('moonrise.lambda.function_name', 'moonrise-m0-queue');
        config()->set('moonrise.lambda.function_version', '7');
        config()->set('moonrise.release', '42');
    }

    #[Test]
    public function each_attempt_logs_the_function_the_invocation_and_the_logical_queue(): void
    {
        $this->handle([$this->record('m-1', SucceedingJobHandler::class, payload: ['moonriseQueue' => 'openai-chat', 'data' => ['secret' => 'canary-payload-value']])]);

        $lines = $this->lines();

        $this->assertSame(['job-attempt-started', 'job-attempt-finished'], array_column($lines, 'moonrise'));
        foreach ($lines as $line) {
            $this->assertSame('moonrise-m0-queue:7', $line['task']);
            $this->assertSame('request-1', $line['request']);
            $this->assertSame('openai-chat', $line['queue']);
            $this->assertSame(42, $line['release']);
        }
        $this->assertSame('done', $lines[1]['outcome']);
        rewind($this->stream);
        $this->assertStringNotContainsString('canary-payload-value', (string) stream_get_contents($this->stream));
    }

    #[Test]
    public function a_delivery_past_its_tries_is_failed_without_running_and_its_line_says_so(): void
    {
        $this->handle([$this->record('m-2', SucceedingJobHandler::class, receives: 3, payload: ['maxTries' => 2])]);

        $lines = $this->lines();

        $this->assertSame(['job-attempt-finished'], array_column($lines, 'moonrise'));
        $this->assertSame(['failed', false, 3], [$lines[0]['outcome'], $lines[0]['ran'], $lines[0]['attempt']]);
    }

    #[Test]
    public function an_attempt_that_runs_has_no_ran_field(): void
    {
        $this->handle([$this->record('m-3', SucceedingJobHandler::class, receives: 2, payload: ['maxTries' => 2])]);

        foreach ($this->lines() as $line) {
            $this->assertArrayNotHasKey('ran', $line);
        }
    }

    #[Test]
    public function without_tries_of_its_own_the_lambdas_tries_decide(): void
    {
        config()->set('moonrise.worker.queue_work_options', json_encode(['tries' => 2]));

        $this->handle([$this->record('m-4', SucceedingJobHandler::class, receives: 3, payload: ['maxTries' => null])]);

        $this->assertSame([['job-attempt-finished', false]], array_map(fn (array $line): array => [$line['moonrise'], $line['ran']], $this->lines()));
    }

    #[Test]
    public function a_queued_class_job_logs_its_start_once_it_runs_and_none_when_failed_on_receive(): void
    {
        $this->handle([$this->classJobRecord('m-5', receives: 1), $this->classJobRecord('m-6', receives: 3)]);

        $this->assertSame([
            ['job-attempt-started', 'uuid-m-5', null],
            ['job-attempt-finished', 'uuid-m-5', null],
            ['job-attempt-finished', 'uuid-m-6', false],
        ], array_map(fn (array $line): array => [$line['moonrise'], $line['uuid'], $line['ran'] ?? null], $this->lines()));
    }

    /** A real queued job (CallQueuedHandler, two tries) as SQS hands it over. */
    private function classJobRecord(string $messageId, int $receives): array
    {
        return $this->record($messageId, CallQueuedHandler::class, receives: $receives, payload: [
            'job' => 'Illuminate\\Queue\\CallQueuedHandler@call',
            'displayName' => TwoTriesJob::class,
            'maxTries' => 2,
            'data' => ['commandName' => TwoTriesJob::class, 'command' => serialize(new TwoTriesJob)],
        ]);
    }

    /** @return list<array<string, mixed>> */
    private function lines(): array
    {
        rewind($this->stream);

        return array_map(fn (string $line): array => json_decode($line, true), array_values(array_filter(explode(PHP_EOL, (string) stream_get_contents($this->stream)))));
    }
}
