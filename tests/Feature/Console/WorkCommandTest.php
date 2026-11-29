<?php

// Feature tests for `php artisan moonrise:work`: the worker entrypoint starts it as a process-group leader, and it
// becomes Horizon or queue:work in place (same pid), with the command line built from the task's variables.

namespace Moonrise\Runtime\Tests\Feature\Console;

use Illuminate\Support\Facades\Artisan;
use Moonrise\Runtime\Process\ReplacesProcess;
use Moonrise\Runtime\Tests\Support\Process\ProcessWasReplaced;
use Moonrise\Runtime\Tests\Support\Process\RecordingProcessReplacement;
use Moonrise\Runtime\Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;

final class WorkCommandTest extends TestCase
{
    private RecordingProcessReplacement $process;

    protected function setUp(): void
    {
        parent::setUp();

        $this->process = new RecordingProcessReplacement;
        $this->app->instance(ReplacesProcess::class, $this->process);
    }

    #[Test]
    public function a_horizon_task_becomes_horizon(): void
    {
        $this->becomesTheWorker();

        $this->assertSame([PHP_BINARY, base_path('artisan'), 'horizon'], $this->process->command);
    }

    #[Test]
    public function a_queue_work_task_becomes_queue_work_with_its_options(): void
    {
        config()->set('moonrise.worker.process_manager', 'queue-work');
        config()->set('moonrise.worker.queues', 'leads-database:leads,leads-database:leads-background');
        config()->set('moonrise.worker.timeout', '180');
        config()->set('moonrise.worker.queue_work_options', '{"tries":5,"backoff":10}');

        $this->becomesTheWorkerUnderPhpLimit('-1', 'Moonrise: starting queue:work leads-database --name=moonrise --queue=leads,leads-background --timeout=180 --tries=5 --backoff=10');

        $this->assertSame([
            PHP_BINARY, base_path('artisan'), 'queue:work', 'leads-database', '--name=moonrise',
            '--queue=leads,leads-background', '--timeout=180', '--tries=5', '--backoff=10',
        ], $this->process->command);
    }

    #[Test]
    public function a_queue_work_task_with_a_low_php_limit_gets_a_limit_above_its_memory_threshold(): void
    {
        $this->queueWorkTask('{"memory":768}');

        $this->becomesTheWorkerUnderPhpLimit('128M', 'Moonrise: starting queue:work leads-database --name=moonrise --queue=leads --timeout=180 --memory=768 (PHP memory_limit 864M)');

        $this->assertSame([
            PHP_BINARY, '-d', 'memory_limit=864M', base_path('artisan'), 'queue:work', 'leads-database', '--name=moonrise',
            '--queue=leads', '--timeout=180', '--memory=768',
        ], $this->process->command);
    }

    #[Test]
    public function a_queue_work_task_without_a_memory_option_still_gets_a_limit_above_the_default_128(): void
    {
        $this->queueWorkTask('{"tries":3}');

        $this->becomesTheWorkerUnderPhpLimit('128M', 'Moonrise: starting queue:work leads-database --name=moonrise --queue=leads --timeout=180 --tries=3 (PHP memory_limit 160M)');

        $this->assertSame([PHP_BINARY, '-d', 'memory_limit=160M', base_path('artisan')], array_slice($this->process->command, 0, 4));
    }

    #[Test]
    public function a_queue_work_task_whose_php_limit_is_already_high_enough_adds_nothing(): void
    {
        $this->queueWorkTask('{"memory":768}');

        $this->becomesTheWorkerUnderPhpLimit('-1', 'Moonrise: starting queue:work leads-database --name=moonrise --queue=leads --timeout=180 --memory=768');

        $this->assertSame([
            PHP_BINARY, base_path('artisan'), 'queue:work', 'leads-database', '--name=moonrise',
            '--queue=leads', '--timeout=180', '--memory=768',
        ], $this->process->command);
    }

    #[Test]
    public function a_horizon_task_is_left_alone_under_a_low_php_limit(): void
    {
        $this->becomesTheWorkerUnderPhpLimit('128M', 'Moonrise: starting horizon');

        $this->assertSame([PHP_BINARY, base_path('artisan'), 'horizon'], $this->process->command);
    }

    #[Test]
    public function the_worker_keeps_this_processs_environment(): void
    {
        putenv('MOONRISE_TEST_MARKER=kept');

        try {
            $this->becomesTheWorker();
        } finally {
            putenv('MOONRISE_TEST_MARKER');
        }

        $this->assertSame('kept', $this->process->environment['MOONRISE_TEST_MARKER'] ?? null);
    }

    #[Test]
    public function a_queue_work_task_on_two_connections_refuses_to_start(): void
    {
        config()->set('moonrise.worker.process_manager', 'queue-work');
        config()->set('moonrise.worker.queues', 'redis:default,leads-database:leads');

        $this->artisan('moonrise:work')
            ->expectsOutputToContain('one connection')
            ->assertFailed();

        $this->assertNull($this->process->command);
    }

    #[Test]
    public function an_unknown_process_manager_refuses_to_start(): void
    {
        config()->set('moonrise.worker.process_manager', 'supervisord');

        $this->artisan('moonrise:work')
            ->expectsOutputToContain('MOONRISE_PROCESS_MANAGER')
            ->assertFailed();

        $this->assertNull($this->process->command);
    }

    private function queueWorkTask(string $options): void
    {
        config()->set('moonrise.worker.process_manager', 'queue-work');
        config()->set('moonrise.worker.queues', 'leads-database:leads');
        config()->set('moonrise.worker.timeout', '180');
        config()->set('moonrise.worker.queue_work_options', $options);
    }

    private function becomesTheWorkerUnderPhpLimit(string $limit, string $expectedLine): void
    {
        $original = ini_get('memory_limit');
        ini_set('memory_limit', $limit);

        try {
            try {
                Artisan::call('moonrise:work');
                $this->fail('moonrise:work should have replaced itself with the worker.');
            } catch (ProcessWasReplaced) {
            }

            $this->assertSame($expectedLine, trim(Artisan::output()));
        } finally {
            ini_set('memory_limit', (string) $original);
        }
    }

    private function becomesTheWorker(): void
    {
        try {
            $this->artisan('moonrise:work')->run();
            $this->fail('moonrise:work should have replaced itself with the worker.');
        } catch (ProcessWasReplaced) {
        }
    }
}
