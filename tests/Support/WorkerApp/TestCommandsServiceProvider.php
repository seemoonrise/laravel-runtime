<?php

// Test-only artisan commands for WorkerApp: create the queue tables, and dispatch LedgerJobs onto a connection.
// (Artisan rebinds a command closure to the command, so the closures call the table helpers statically.)
// Two switches play an app misbehaving: MOONRISE_TEST_FOREIGN_POP=1 registers the app's own popUsing for "moonrise";
// MOONRISE_TEST_FORGET_JOB_ATTEMPTED=1 removes every JobAttempted listener once the app has booted.

namespace Moonrise\Runtime\Tests\Support\WorkerApp;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Queue\Events\JobAttempted;
use Illuminate\Queue\Worker;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;

final class TestCommandsServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        if (getenv('MOONRISE_TEST_FOREIGN_POP') === '1') {
            Worker::popUsing('moonrise', fn (callable $pop, string $queue) => $pop($queue));
        }

        if (getenv('MOONRISE_TEST_FORGET_JOB_ATTEMPTED') === '1') {
            $this->app->booted(fn () => $this->app['events']->forget(JobAttempted::class));
        }

        Artisan::command('moonrise-test:config {key}', function (string $key): void {
            $this->line((string) json_encode(config($key)));
        });

        Artisan::command('moonrise-test:migrate', function (): void {
            TestCommandsServiceProvider::createJobsTable();
            TestCommandsServiceProvider::createFailedJobsTable();
        });

        Artisan::command(
            'moonrise-test:dispatch {id} {--connection=database} {--queue=default} {--seconds=0} {--behaviour=succeed} {--delay=0} {--tries=1}',
            function (string $id): void {
                $job = new LedgerJob(
                    ledger: storage_path('ledger'),
                    id: $id,
                    seconds: (float) $this->option('seconds'),
                    behaviour: (string) $this->option('behaviour'),
                );
                $job->tries = (int) $this->option('tries');

                $queue = Queue::connection($this->option('connection'));
                $delay = (int) $this->option('delay');

                $delay > 0 ? $queue->later($delay, $job, '', $this->option('queue')) : $queue->push($job, '', $this->option('queue'));
            },
        );
    }

    public static function createJobsTable(): void
    {
        Schema::create('jobs', function (Blueprint $table): void {
            $table->id();
            $table->string('queue')->index();
            $table->longText('payload');
            $table->unsignedTinyInteger('attempts');
            $table->unsignedInteger('reserved_at')->nullable();
            $table->unsignedInteger('available_at');
            $table->unsignedInteger('created_at');
        });
    }

    public static function createFailedJobsTable(): void
    {
        Schema::create('failed_jobs', function (Blueprint $table): void {
            $table->id();
            $table->string('uuid')->unique();
            $table->text('connection');
            $table->text('queue');
            $table->longText('payload');
            $table->longText('exception');
            $table->timestamp('failed_at')->useCurrent();
        });
    }
}
