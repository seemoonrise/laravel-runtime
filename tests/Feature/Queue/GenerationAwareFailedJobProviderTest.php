<?php

// Feature tests for the generation-aware failed-job store (M5-D6), which replaces Laravel's database-uuids provider on both targets: a failure is one row per uuid; the same failure recorded again (a duplicate delivery, the same generation) changes nothing; a retried job (a new moonriseFailureGeneration) that fails again replaces its row's payload, exception and time in place, keeping the uuid batches count by. Container workers (queue:work) record through it too. Other drivers are left as they are.

namespace Moonrise\Runtime\Tests\Feature\Queue;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Queue\Failed\DatabaseUuidFailedJobProvider;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Moonrise\Runtime\Queue\GenerationAwareFailedJobProvider;
use Moonrise\Runtime\Tests\Support\Lambda\ThrowingJobHandler;
use Moonrise\Runtime\Tests\TestCase;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;

final class GenerationAwareFailedJobProviderTest extends TestCase
{
    /** @var array<string, string> queue.failed; a #[DefineEnvironment] method (which runs first) may change it */
    private array $failedJobStore = ['driver' => 'database-uuids', 'database' => 'testing', 'table' => 'failed_jobs'];

    protected function defineEnvironment($app): void
    {
        $app['config']->set('queue.failed', $this->failedJobStore);
        $app['config']->set('queue.connections.database', ['driver' => 'database', 'connection' => 'testing', 'table' => 'jobs', 'queue' => 'default', 'retry_after' => 90]);
    }

    protected function setUp(): void
    {
        parent::setUp();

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

    #[Test]
    public function database_uuids_is_recorded_through_the_generation_aware_store(): void
    {
        $this->assertInstanceOf(GenerationAwareFailedJobProvider::class, $this->app['queue.failer']);
    }

    #[Test]
    #[DefineEnvironment('useTheNullDriver')]
    public function other_drivers_are_left_as_they_are(): void
    {
        $this->assertNotInstanceOf(DatabaseUuidFailedJobProvider::class, $this->app['queue.failer']);
    }

    #[Test]
    public function the_same_failure_recorded_twice_is_one_row_unchanged(): void
    {
        $failer = $this->app['queue.failer'];

        $failer->log('sqs', 'reports', $this->payload('job-1'), new RuntimeException('first'));
        $failer->log('sqs', 'reports', $this->payload('job-1'), new RuntimeException('duplicate delivery'));

        $this->assertSame(1, DB::table('failed_jobs')->count());
        $this->assertStringContainsString('first', (string) DB::table('failed_jobs')->value('exception'));
    }

    #[Test]
    public function a_retried_jobs_new_failure_replaces_its_row_in_place(): void
    {
        $failer = $this->app['queue.failer'];
        $failer->log('sqs', 'reports', $this->payload('job-1'), new RuntimeException('first'));
        $id = DB::table('failed_jobs')->value('id');

        $failer->log('redis', 'reports-redis', $this->payload('job-1', generation: '01JRETRY'), new RuntimeException('after the retry'));

        $row = DB::table('failed_jobs')->first();
        $this->assertSame(1, DB::table('failed_jobs')->count());
        $this->assertSame($id, $row->id);
        $this->assertStringContainsString('after the retry', $row->exception);
        $this->assertSame('01JRETRY', json_decode($row->payload, true)['moonriseFailureGeneration']);
        $this->assertSame('redis', $row->connection);

        $failer->log('redis', 'reports-redis', $this->payload('job-1', generation: '01JRETRY'), new RuntimeException('its duplicate delivery'));
        $this->assertStringContainsString('after the retry', (string) DB::table('failed_jobs')->value('exception'));
    }

    #[Test]
    public function a_late_delivery_of_an_older_generation_never_replaces_a_newer_failure(): void
    {
        $failer = $this->app['queue.failer'];
        $failer->log('sqs', 'reports', $this->payload('job-1'), new RuntimeException('original'));
        $failer->log('sqs', 'reports', $this->payload('job-1', generation: '01JB'), new RuntimeException('retry B'));

        $failer->log('sqs', 'reports', $this->payload('job-1'), new RuntimeException('a late original'));
        $failer->log('sqs', 'reports', $this->payload('job-1', generation: '01JA'), new RuntimeException('a late retry A'));

        $this->assertStringContainsString('retry B', (string) DB::table('failed_jobs')->value('exception'));
        $this->assertSame('01JB', json_decode((string) DB::table('failed_jobs')->value('payload'), true)['moonriseFailureGeneration']);
    }

    #[Test]
    public function a_retry_generation_always_sorts_after_the_one_it_replaces(): void
    {
        $ahead = 'ZZZZZZZZZZZZZZZZZZZZZZZZZZ';

        $retried = GenerationAwareFailedJobProvider::withNewGeneration($this->payload('job-1', generation: $ahead));

        $this->assertTrue(GenerationAwareFailedJobProvider::isNewer(GenerationAwareFailedJobProvider::generationOf($retried), $ahead), 'Even when another process\'s clock was ahead.');
    }

    #[Test]
    public function a_container_worker_records_through_it(): void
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
        Queue::connection('database')->pushRaw($this->payload('job-1', maxTries: 1), 'default');

        Artisan::call('queue:work', ['connection' => 'database', '--once' => true]);

        $this->assertSame(['job-1'], DB::table('failed_jobs')->pluck('uuid')->all());
    }

    protected function useTheNullDriver($app): void
    {
        $this->failedJobStore = ['driver' => 'null'];
    }

    private function payload(string $uuid, ?string $generation = null, int $maxTries = 3): string
    {
        return json_encode(array_filter([
            'uuid' => $uuid,
            'displayName' => ThrowingJobHandler::class,
            'job' => ThrowingJobHandler::class.'@fire',
            'maxTries' => $maxTries,
            'attempts' => 0,
            'data' => [],
            'moonriseFailureGeneration' => $generation,
        ], fn (mixed $value): bool => $value !== null));
    }
}
