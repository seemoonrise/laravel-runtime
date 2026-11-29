<?php

// Feature tests for M5-D4's acknowledged failure on Lambda. Laravel's fail() deletes the message before JobFailed records it, and Bref's listener swallows a recording that failed, so a failed job could vanish. Moonrise defers that delete: the message is deleted only once the failure is in a shared, durable store (database-uuids); otherwise it is reported as a batch-item failure and SQS delivers it again. A duplicate delivery finds the row it already wrote. Moonrise's listener replaces Bref's: one row per failure.

namespace Moonrise\Runtime\Tests\Feature\Lambda;

use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;
use Moonrise\Runtime\Tests\Support\Lambda\FailingBatchedJob;
use Moonrise\Runtime\Tests\Support\Lambda\HandlesSqsBatches;
use Moonrise\Runtime\Tests\Support\Lambda\RolledBackFailureJobHandler;
use Moonrise\Runtime\Tests\Support\Lambda\ThrowingJobHandler;
use Moonrise\Runtime\Tests\TestCase;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use PHPUnit\Framework\Attributes\Test;

final class DurableFailureTest extends TestCase
{
    use HandlesSqsBatches;

    protected function setUp(): void
    {
        $this->setUpLambda();
        Exceptions::fake();
    }

    #[Test]
    public function with_the_failure_store_down_the_message_is_kept_and_reported(): void
    {
        Schema::drop('failed_jobs');

        $result = $this->handle([$this->failingOnItsLastTry('m-1')]);

        $this->assertSame(['batchItemFailures' => [['itemIdentifier' => 'm-1']]], $result);
        $this->assertNotContains('DeleteMessage', $this->sqsOperations());
    }

    #[Test]
    public function a_store_that_cannot_write_never_has_the_payload_reported(): void
    {
        Schema::drop('failed_jobs');

        $this->handle([$this->record('m-1', ThrowingJobHandler::class, payload: ['maxTries' => 1, 'data' => ['secret' => 'failure-canary-8']])]);

        Exceptions::assertReported(fn (\RuntimeException $reported): bool => str_contains($reported->getMessage(), 'uuid-m-1'));
        foreach (Exceptions::reported() as $reported) {
            $this->assertStringNotContainsString('failure-canary-8', $reported->getMessage());
        }
    }

    #[Test]
    public function once_the_store_is_back_the_next_delivery_records_it_and_deletes_the_message(): void
    {
        Schema::rename('failed_jobs', 'failed_jobs_away');
        $this->handle([$this->failingOnItsLastTry('m-1')]);
        Schema::rename('failed_jobs_away', 'failed_jobs');

        $result = $this->handle([$this->record('m-1', ThrowingJobHandler::class, receives: 2, payload: ['maxTries' => 1])]);

        $this->assertNull($result);
        $this->assertSame(1, $this->failedJobCount());
        $this->assertSame(['DeleteMessage'], $this->sqsOperations());
    }

    #[Test]
    public function a_duplicate_delivery_of_a_recorded_failure_finds_its_row_and_deletes_the_message(): void
    {
        $this->handle([$this->failingOnItsLastTry('m-1')]);
        $this->sqsCalls = [];

        $result = $this->handle([$this->record('m-1', ThrowingJobHandler::class, receives: 2, payload: ['maxTries' => 1])]);

        $this->assertNull($result);
        $this->assertSame(1, $this->failedJobCount());
        $this->assertSame(['DeleteMessage'], $this->sqsOperations());
        Exceptions::assertNotReported(fn (\Throwable $e): bool => $e instanceof QueryException);
    }

    #[Test]
    public function a_failure_rolled_back_with_the_jobs_transaction_is_never_acknowledged(): void
    {
        $result = $this->handle([$this->record('m-1', RolledBackFailureJobHandler::class)]);

        $this->assertSame(0, $this->failedJobCount());
        $this->assertSame(['batchItemFailures' => [['itemIdentifier' => 'm-1']]], $result);
        $this->assertNotContains('DeleteMessage', $this->sqsOperations());
    }

    #[Test]
    public function bodies_without_a_uuid_are_never_acknowledged_or_merged(): void
    {
        $result = $this->handle([
            $this->withoutUuid($this->failingOnItsLastTry('m-1'), 'first body'),
            $this->withoutUuid($this->failingOnItsLastTry('m-2'), 'second body'),
        ]);

        $this->assertSame(['batchItemFailures' => [['itemIdentifier' => 'm-1'], ['itemIdentifier' => 'm-2']]], $result, 'Both stay for SQS, and so for the DLQ.');
        $this->assertNotContains('DeleteMessage', $this->sqsOperations());
    }

    #[Test]
    public function a_failure_delivered_again_after_the_store_was_down_counts_once_in_its_batch(): void
    {
        $this->batchTable();
        DB::table('job_batches')->insert(['id' => 'batch-1', 'name' => '', 'total_jobs' => 1, 'pending_jobs' => 1, 'failed_jobs' => 0, 'failed_job_ids' => '[]', 'options' => serialize([]), 'created_at' => time()]);
        $record = $this->batchedRecord('m-1', 'batch-1');

        Schema::rename('failed_jobs', 'failed_jobs_away');
        $this->handle([$record]);
        Schema::rename('failed_jobs_away', 'failed_jobs');
        $this->handle([[...$record, 'attributes' => [...$record['attributes'], 'ApproximateReceiveCount' => '2']]]);

        $batch = DB::table('job_batches')->first();
        $this->assertSame(1, (int) $batch->failed_jobs, 'Laravel counts a batch failure before JobFailed; the second delivery must not count it again.');
        $this->assertSame(['uuid-m-1'], json_decode($batch->failed_job_ids, true));
        $this->assertSame(1, $this->failedJobCount());
    }

    #[Test]
    public function an_unreadable_body_is_left_for_sqs_untouched(): void
    {
        $record = [...$this->record('m-1', ThrowingJobHandler::class), 'body' => 'not a job', 'md5OfBody' => md5('not a job')];

        $result = $this->handle([$record]);

        $this->assertSame(['batchItemFailures' => [['itemIdentifier' => 'm-1']]], $result);
        $this->assertSame([], $this->sqsOperations(), 'Never re-sent as a rewritten body, never deleted: the DLQ keeps it.');
    }

    #[Test]
    #[DefineEnvironment('useTheFileDriver')]
    public function a_failure_the_file_driver_keeps_is_never_acknowledged(): void
    {
        try {
            $result = $this->handle([$this->failingOnItsLastTry('m-1')]);
        } finally {
            @unlink($this->failedJobStore['path']);
        }

        $this->assertSame(['batchItemFailures' => [['itemIdentifier' => 'm-1']]], $result, '/tmp dies with the instance.');
        $this->assertNotContains('DeleteMessage', $this->sqsOperations());
    }

    #[Test]
    #[DefineEnvironment('usePlainFailedJobsTable')]
    public function brefs_listener_does_not_record_beside_moonrises(): void
    {
        Schema::create('failed_jobs_plain', function (Blueprint $table): void {
            $table->id();
            $table->text('connection');
            $table->text('queue');
            $table->longText('payload');
            $table->longText('exception');
            $table->timestamp('failed_at')->useCurrent();
        });

        $this->handle([$this->failingOnItsLastTry('m-1')]);

        $this->assertSame(1, DB::table('failed_jobs_plain')->count());
    }

    protected function useTheFileDriver($app): void
    {
        $this->failedJobStore = ['driver' => 'file', 'path' => sys_get_temp_dir().'/moonrise-failed-jobs-'.bin2hex(random_bytes(4)).'.json'];
    }

    /** Before boot, so a listener that captured the failer then (Bref's) writes to this table too. */
    protected function usePlainFailedJobsTable($app): void
    {
        $this->failedJobStore = ['driver' => 'database', 'database' => 'testing', 'table' => 'failed_jobs_plain'];
    }

    private function batchTable(): void
    {
        config()->set('queue.batching', ['database' => 'testing', 'table' => 'job_batches']);
        Schema::create('job_batches', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('name');
            $table->integer('total_jobs');
            $table->integer('pending_jobs');
            $table->integer('failed_jobs');
            $table->longText('failed_job_ids');
            $table->mediumText('options')->nullable();
            $table->integer('cancelled_at')->nullable();
            $table->integer('created_at');
            $table->integer('finished_at')->nullable();
        });
    }

    /** A record of a FailingBatchedJob in batch $batchId, on its one try. */
    private function batchedRecord(string $messageId, string $batchId): array
    {
        $job = (new FailingBatchedJob)->withBatchId($batchId);
        $body = json_encode([
            'uuid' => "uuid-{$messageId}",
            'displayName' => FailingBatchedJob::class,
            'job' => 'Illuminate\\Queue\\CallQueuedHandler@call',
            'maxTries' => 1,
            'attempts' => 0,
            'data' => ['commandName' => FailingBatchedJob::class, 'command' => serialize($job), 'batchId' => $batchId],
        ]);

        return [...$this->record($messageId, ThrowingJobHandler::class), 'body' => $body, 'md5OfBody' => md5($body)];
    }

    /** @param array<string, mixed> $record */
    private function withoutUuid(array $record, string $marker): array
    {
        $body = json_decode($record['body'], true);
        unset($body['uuid']);
        $body['marker'] = $marker;

        return [...$record, 'body' => json_encode($body), 'md5OfBody' => md5(json_encode($body))];
    }

    /** A job that throws on the one try it has. */
    private function failingOnItsLastTry(string $messageId): array
    {
        return $this->record($messageId, ThrowingJobHandler::class, payload: ['maxTries' => 1]);
    }
}
