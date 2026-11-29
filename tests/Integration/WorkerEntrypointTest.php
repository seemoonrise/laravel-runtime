<?php

// The worker task end to end with real processes: bin/moonrise-worker in a WorkerApp, against the fake AWS server
// (SSM live-release parameter, ECS agent, task metadata, container credentials). A queue-work worker reaches its
// backend, the drain loop logs worker-ready once with the task ARN, jobs log their start and end lines, and when a
// newer release goes live the worker finishes the job in hand and the task exits 0.

namespace Moonrise\Runtime\Tests\Integration;

use Moonrise\Runtime\Tests\Support\BackgroundProcess;
use Moonrise\Runtime\Tests\Support\FakeAws\FakeAwsServer;
use Moonrise\Runtime\Tests\Support\WorkerApp\WorkerApp;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[RequiresPhpExtension('pcntl')]
#[RequiresPhpExtension('posix')]
final class WorkerEntrypointTest extends TestCase
{
    private const string PARAMETER = '/moonrise/a1b2c3/workloads/leads/live-release';

    private const string TASK_ARN = 'arn:aws:ecs:us-east-2:123456789012:task/moonrise-fake/0123456789abcdef';

    private WorkerApp $app;

    private FakeAwsServer $aws;

    protected function setUp(): void
    {
        $this->app = WorkerApp::create();
        $this->app->migrate();
        mkdir($this->app->path('aws'));
        $this->aws = FakeAwsServer::start($this->app->path('aws'));
        $this->aws->putParameters([self::PARAMETER => '7']);
    }

    protected function tearDown(): void
    {
        $this->aws->stop();
        $this->app->destroy();
    }

    #[Test]
    public function a_queue_work_task_reports_ready_logs_its_jobs_and_drains_when_replaced(): void
    {
        $task = $this->startTask();

        $this->assertTrue($this->app->waitFor(fn () => $this->linesOf($task, 'worker-ready') !== []), $task->stderr());

        $this->app->dispatch('long', ['seconds' => '3']);
        $this->assertTrue($this->app->waitFor(fn () => $this->app->ledger('long', 'started.1') !== null), $task->stderr());

        $this->aws->putParameters([self::PARAMETER => '8']);

        $this->assertSame(0, $task->wait(60), $task->stderr());
        $this->assertNotNull($this->app->ledger('long', 'finished.1'), 'The job in hand did not finish before the task exited.');

        $this->assertSame([['moonrise' => 'worker-ready', 'release' => 7, 'task' => self::TASK_ARN]], $this->linesOf($task, 'worker-ready'));
        $this->assertSame(['long'], $this->ledgerIdsIn($this->linesOf($task, 'job-attempt-started')));
        $finished = $this->linesOf($task, 'job-attempt-finished');
        $this->assertSame([[self::TASK_ARN, 7, 'done', false]], array_map(fn (array $line) => [$line['task'], $line['release'], $line['outcome'], $line['exception']], $finished));
        $this->assertSame([true, false], array_values(array_unique(array_column($this->aws->requests('ecs-agent'), 'protection'))));
    }

    private function startTask(): BackgroundProcess
    {
        return $this->app->startCommand(['/bin/bash', dirname(__DIR__, 2).'/bin/moonrise-worker'], [
            'MOONRISE_RELEASE' => '7',
            'MOONRISE_RELEASE_PARAMETER' => self::PARAMETER,
            'MOONRISE_PROCESS_MANAGER' => 'queue-work',
            'MOONRISE_WORKER_QUEUES' => 'database:default',
            'MOONRISE_WORKER_TIMEOUT' => '60',
            'MOONRISE_QUEUE_WORK_OPTIONS' => '{"sleep":1}',
            'MOONRISE_DRAIN_TICK_SECONDS' => '1',
            'MOONRISE_PREFLIGHT_RETRY_SECONDS' => '0',
            'ECS_AGENT_URI' => $this->aws->url('/agent'),
            'ECS_CONTAINER_METADATA_URI_V4' => $this->aws->url('/metadata'),
            'AWS_CONTAINER_CREDENTIALS_FULL_URI' => $this->aws->url('/creds'),
            'AWS_ENDPOINT_URL' => $this->aws->url(),
            'AWS_REGION' => 'us-east-2',
        ]);
    }

    /** @return list<array<string, mixed>> the task's {"moonrise": $event} lines */
    private function linesOf(BackgroundProcess $task, string $event): array
    {
        $lines = [];

        foreach (explode("\n", $task->stderr()) as $line) {
            $decoded = json_decode($line, true);

            if (is_array($decoded) && ($decoded['moonrise'] ?? null) === $event) {
                $lines[] = $decoded;
            }
        }

        return $lines;
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     * @return list<string>
     */
    private function ledgerIdsIn(array $lines): array
    {
        return array_map(fn (array $line) => $line['job'] === 'Moonrise\\Runtime\\Tests\\Support\\WorkerApp\\LedgerJob' ? 'long' : $line['job'], $lines);
    }
}
