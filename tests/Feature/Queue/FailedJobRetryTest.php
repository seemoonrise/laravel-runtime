<?php

// Feature tests for where `moonrise:failed-jobs retry` sends a failure (M5-D6): to the connection and queue it recorded, as queue:retry does, while its logical queue is still placed there; once that queue has moved (its stamp names a queue now placed elsewhere) the retry is refused naming both placements, unless --to-current-placement sends it to the new one. A retry never reroutes silently. An unstamped job goes to its recorded queue; a quarantined dead letter is never retried. The retried payload keeps its uuid, gets a new generation and starts its attempts again; the failure is forgotten only once the push succeeded.

namespace Moonrise\Runtime\Tests\Feature\Queue;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;
use Moonrise\Runtime\Queue\GenerationAwareFailedJobProvider;
use Moonrise\Runtime\Tests\Support\Queue\RoutesQueues;
use Moonrise\Runtime\Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;

final class FailedJobRetryTest extends TestCase
{
    use RoutesQueues;

    protected function defineEnvironment($app): void
    {
        $this->useRoutedQueues($app);
        $app['config']->set('queue.failed', ['driver' => 'database-uuids', 'database' => 'testing', 'table' => 'failed_jobs']);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->createQueueTables();
        $this->createFailedJobsTable();
    }

    protected function tearDown(): void
    {
        $this->forgetRedisKeys();

        parent::tearDown();
    }

    #[Test]
    public function a_failure_goes_back_to_its_recorded_connection_and_queue_with_its_uuid_and_a_new_generation(): void
    {
        $this->record('database', 'reports-db', 'job-1', ['moonriseQueue' => 'reports', 'attempts' => 2]);

        $this->assertSame(0, $this->retry(['job-1']));

        $pushed = $this->databasePayloads('reports-db');
        $this->assertCount(1, $pushed);
        $this->assertSame('job-1', $pushed[0]['uuid']);
        $this->assertSame(0, $pushed[0]['attempts']);
        $this->assertMatchesRegularExpression('/^[0-9A-HJKMNP-TV-Z]{26}$/', $pushed[0][GenerationAwareFailedJobProvider::GENERATION]);
        $this->assertSame([], $this->failedRows(), 'Forgotten once the push succeeded.');
    }

    #[Test]
    public function after_its_queue_moved_the_retry_is_refused_naming_both_placements(): void
    {
        $this->requireRedis();
        $this->record('redis', 'default', 'job-1', ['moonriseQueue' => 'default']);
        $this->moveDefaultToSqs();

        $this->assertNotSame(0, $this->retry(['job-1']));

        $output = (string) Artisan::output();
        $this->assertStringContainsString('redis: default', $output);
        $this->assertStringContainsString('sqs: moonrise-t-default', $output);
        $this->assertSame([], $this->redisPayloads('default'));
        $this->assertCount(1, $this->failedRows(), 'Kept, for the person to choose.');
    }

    #[Test]
    public function to_the_current_placement_sends_it_where_its_queue_is_now(): void
    {
        $this->record('redis', 'default', 'job-1', ['moonriseQueue' => 'default']);
        $this->moveDefaultToSqs();

        $this->assertSame(0, $this->retry(['job-1'], ['--to-current-placement' => true]));

        $this->assertSame('https://sqs.us-east-2.amazonaws.com/123456789012/moonrise-t-default', $this->sqsCalls[0]['args']['QueueUrl']);
        $this->assertSame('job-1', $this->sqsPayloads()[0]['uuid']);
        $this->assertSame([], $this->failedRows());
    }

    #[Test]
    public function a_failure_lambda_recorded_under_its_queue_url_goes_back_to_that_queue(): void
    {
        $this->record('sqs', 'https://sqs.us-east-2.amazonaws.com/123456789012/moonrise-t-openai-chat', 'job-1', ['moonriseQueue' => 'openai-chat']);

        $this->assertSame(0, $this->retry(['job-1']));

        $this->assertSame('https://sqs.us-east-2.amazonaws.com/123456789012/moonrise-t-openai-chat', $this->sqsCalls[0]['args']['QueueUrl']);
    }

    #[Test]
    public function an_unstamped_failure_goes_to_its_recorded_queue(): void
    {
        $this->record('database', 'legacy-queue', 'job-1');

        $this->assertSame(0, $this->retry(['job-1']));

        $this->assertCount(1, $this->databasePayloads('legacy-queue'));
    }

    #[Test]
    public function a_failed_push_keeps_the_failure(): void
    {
        $this->record('sqs', 'moonrise-t-openai-chat', 'job-1', ['moonriseQueue' => 'openai-chat']);
        config()->set('queue.connections.sqs.handler', fn () => throw new RuntimeException('SQS is down'));

        $this->assertNotSame(0, $this->retry(['job-1']));

        $this->assertCount(1, $this->failedRows());
    }

    #[Test]
    public function a_failed_push_never_prints_or_reports_the_payload(): void
    {
        Exceptions::fake();
        $this->record('database', 'reports-db', 'job-1', ['moonriseQueue' => 'reports', 'data' => ['secret' => 'payload-canary-55']]);
        Schema::drop('jobs');

        $this->assertNotSame(0, $this->retry(['job-1']));

        $this->assertStringNotContainsString('payload-canary-55', (string) Artisan::output());
        Exceptions::assertReported(fn (RuntimeException $reported): bool => str_contains($reported->getMessage(), 'retrying failed job [job-1]'));
        foreach (Exceptions::reported() as $reported) {
            $this->assertStringNotContainsString('payload-canary-55', $reported->getMessage());
        }
        $this->assertCount(1, $this->failedRows());
    }

    #[Test]
    public function a_quarantined_dead_letter_is_never_retried(): void
    {
        $this->app['queue.failer']->log('sqs', 'moonrise-t-openai-chat', json_encode(['uuid' => 'quarantine-1', 'moonriseQuarantine' => true, 'displayName' => 'Unreadable message', 'messageId' => 'm-1', 'body' => 'not json']), new RuntimeException('dead-lettered'));

        $this->assertNotSame(0, $this->retry(['quarantine-1']));

        $this->assertSame([], $this->sqsCalls);
        $this->assertCount(1, $this->failedRows());
    }

    #[Test]
    public function an_unknown_uuid_is_reported_and_the_others_still_retried(): void
    {
        $this->record('database', 'reports-db', 'job-1', ['moonriseQueue' => 'reports']);

        $this->assertNotSame(0, $this->retry(['missing', 'job-1']));

        $this->assertCount(1, $this->databasePayloads('reports-db'));
        $this->assertStringContainsString('missing', (string) Artisan::output());
    }

    private function moveDefaultToSqs(): void
    {
        config()->set('moonrise.queues.routes', json_encode(['routes' => [...self::routes()['routes'], 'default' => ['connection' => 'sqs', 'queue' => 'moonrise-t-default']]]));
        $this->forgetTheRouterConnection();
    }

    /** @param array<string, mixed> $payload */
    private function record(string $connection, string $queue, string $uuid, array $payload = []): void
    {
        $this->app['queue.failer']->log($connection, $queue, self::failingPayload($uuid, $payload), new RuntimeException('It failed'));
    }

    /**
     * @param  list<string>  $uuids
     * @param  array<string, mixed>  $options
     */
    private function retry(array $uuids, array $options = []): int
    {
        return Artisan::call('moonrise:failed-jobs', ['action' => 'retry', 'uuids' => $uuids, '--json' => true, ...$options]);
    }
}
