<?php

// Feature tests for `moonrise:dead-letters collect` (M5-D5): it receives from the DLQ ("<physical>-dlq") of every SQS queue in MOONRISE_QUEUE_INVENTORY, records each message as a failure (exception Moonrise\Runtime\Queue\DeadLettered, "dead-lettered after N receives") through the generation-aware store, and only then deletes it. A crash in between collects the same uuid again without a second row or an exception, and two collectors at once record it once. An unreadable body becomes one quarantine row, under the same synthetic uuid every time, that can be forgotten but never retried. The null and file stores, which would keep nothing durable, are refused.

namespace Moonrise\Runtime\Tests\Feature\Queue;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;
use Moonrise\Runtime\Queue\DeadLettered;
use Moonrise\Runtime\Tests\Support\Queue\RoutesQueues;
use Moonrise\Runtime\Tests\TestCase;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;

final class DeadLetterCollectorTest extends TestCase
{
    use RoutesQueues;

    private const string PREFIX = 'https://sqs.us-east-2.amazonaws.com/123456789012/';

    /** @var array<string, string> a #[DefineEnvironment] method (which runs first) may change it */
    private array $failedJobStore = ['driver' => 'database-uuids', 'database' => 'testing', 'table' => 'failed_jobs'];

    /** A #[DefineEnvironment] method may turn routing off: the queue Lambdas then consume queue.default. */
    private bool $routed = true;

    protected function defineEnvironment($app): void
    {
        $this->useRoutedQueues($app);
        $this->routed || $this->routeNothing($app);
        $app['config']->set('queue.failed', $this->failedJobStore);
        $app['config']->set('moonrise.queues.inventory', json_encode(['sqs' => ['moonrise-t-openai-chat', 'moonrise-t-draining']]));
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->createFailedJobsTable();
    }

    #[Test]
    public function a_dead_letter_is_recorded_and_only_then_deleted(): void
    {
        $this->deadLetter('moonrise-t-openai-chat', 'm-1', self::failingPayload('job-1', ['moonriseQueue' => 'openai-chat']), receives: 5);
        $this->onSqsDelete = fn () => $this->assertSame(1, DB::table('failed_jobs')->count(), 'Recorded before the delete.');

        $summary = $this->collect();

        $row = $this->failedRows()[0];
        $this->assertSame(['job-1', 'sqs', 'moonrise-t-openai-chat'], [$row['uuid'], $row['connection'], $row['queue']]);
        $this->assertStringStartsWith(DeadLettered::class.': dead-lettered after 5 receives', $row['exception']);
        $this->assertSame([], $this->sqsInbox[self::PREFIX.'moonrise-t-openai-chat-dlq']);
        $this->assertSame(1, $summary['collected']);
    }

    #[Test]
    public function every_queue_in_the_inventory_has_its_dlq_collected(): void
    {
        $this->collect();

        $this->assertEqualsCanonicalizing(
            [self::PREFIX.'moonrise-t-openai-chat-dlq', self::PREFIX.'moonrise-t-draining-dlq'],
            array_column(array_column(array_filter($this->sqsCalls, fn (array $call): bool => $call['name'] === 'ReceiveMessage'), 'args'), 'QueueUrl'),
        );
    }

    #[Test]
    public function a_crash_between_recording_and_deleting_collects_it_again_without_a_second_row(): void
    {
        $this->deadLetter('moonrise-t-openai-chat', 'm-1', self::failingPayload('job-1'));
        $this->onSqsDelete = fn () => throw new RuntimeException('The collector died here.');
        $this->collect(expectSuccess: false);
        $this->onSqsDelete = null;

        $this->collect();

        $this->assertCount(1, $this->failedRows());
        $this->assertSame([], $this->sqsInbox[self::PREFIX.'moonrise-t-openai-chat-dlq']);
    }

    #[Test]
    public function two_collectors_at_once_record_it_once(): void
    {
        $this->deadLetter('moonrise-t-openai-chat', 'm-1', self::failingPayload('job-1'));
        $second = false;
        $this->onSqsDelete = function () use (&$second): void {
            if (! $second) {
                $second = true;
                $this->collect();
            }
        };

        $this->collect();

        $this->assertCount(1, $this->failedRows());
    }

    #[Test]
    public function an_unreadable_body_is_one_quarantine_row_that_is_never_retried(): void
    {
        $this->deadLetter('moonrise-t-openai-chat', 'm-9', 'not a job');
        $this->onSqsDelete = fn () => throw new RuntimeException('Collected again later.');
        $this->collect(expectSuccess: false);
        $this->onSqsDelete = null;
        $this->collect();

        $rows = $this->failedRows();
        $this->assertCount(1, $rows, 'The same synthetic uuid each time.');
        $payload = json_decode($rows[0]['payload'], true);
        $this->assertTrue($payload['moonriseQuarantine']);
        $this->assertSame('not a job', $payload['body']);
        $this->assertSame('m-9', $payload['messageId']);

        $this->assertNotSame(0, Artisan::call('moonrise:failed-jobs', ['action' => 'retry', 'uuids' => [$rows[0]['uuid']], '--json' => true]));
        $this->assertSame(0, Artisan::call('moonrise:failed-jobs', ['action' => 'forget', 'uuids' => [$rows[0]['uuid']], '--json' => true]));
    }

    #[Test]
    public function it_refuses_to_collect_inside_an_open_transaction(): void
    {
        $this->deadLetter('moonrise-t-openai-chat', 'm-1', self::failingPayload('job-1'));
        DB::beginTransaction();

        try {
            $this->collect(expectSuccess: false);
        } finally {
            DB::rollBack();
        }

        $this->assertCount(1, $this->sqsInbox[self::PREFIX.'moonrise-t-openai-chat-dlq'], 'A row that could still be rolled back never lets the message go.');
    }

    #[Test]
    public function a_store_that_cannot_write_never_has_the_body_reported(): void
    {
        Exceptions::fake();
        $this->deadLetter('moonrise-t-openai-chat', 'm-1', self::failingPayload('job-1', ['data' => ['secret' => 'dead-letter-canary-3']]));
        Schema::drop('failed_jobs');

        $this->collect(expectSuccess: false);

        Exceptions::assertReported(fn (RuntimeException $reported): bool => str_contains($reported->getMessage(), 'm-1'));
        foreach (Exceptions::reported() as $reported) {
            $this->assertStringNotContainsString('dead-letter-canary-3', $reported->getMessage());
            $this->assertNull($reported->getPrevious());
        }
    }

    #[Test]
    public function it_collects_at_most_the_limit(): void
    {
        foreach ([1, 2, 3] as $number) {
            $this->deadLetter('moonrise-t-openai-chat', "m-{$number}", self::failingPayload("job-{$number}"));
        }

        $this->collect(['--limit' => 2]);

        $this->assertCount(2, $this->failedRows());
        $this->assertCount(1, $this->sqsInbox[self::PREFIX.'moonrise-t-openai-chat-dlq']);
    }

    #[Test]
    #[DefineEnvironment('useTheNullDriver')]
    #[TestWith(['null'])]
    public function a_store_that_keeps_nothing_durable_is_refused(string $driver): void
    {
        $this->deadLetter('moonrise-t-openai-chat', 'm-1', self::failingPayload('job-1'));

        $this->assertNotSame(0, Artisan::call('moonrise:dead-letters', ['action' => 'collect', '--json' => true]));

        $this->assertCount(1, $this->sqsInbox[self::PREFIX.'moonrise-t-openai-chat-dlq'], 'Nothing was taken off the DLQ.');
    }

    #[Test]
    #[DefineEnvironment('useTheFileDriver')]
    public function the_file_store_is_refused_too(): void
    {
        $this->assertNotSame(0, Artisan::call('moonrise:dead-letters', ['action' => 'collect', '--json' => true]));
        $this->assertSame([], array_filter($this->sqsCalls, fn (array $call): bool => $call['name'] === 'ReceiveMessage'));
    }

    #[Test]
    #[DefineEnvironment('withoutRouting')]
    public function without_routing_it_collects_through_the_default_connection_the_queue_lambdas_use(): void
    {
        $this->deadLetter('moonrise-t-openai-chat', 'm-1', self::failingPayload('job-1'));

        $summary = $this->collect();

        $this->assertSame(1, $summary['collected']);
        $this->assertSame('jobs-sqs', DB::table('failed_jobs')->value('connection'), 'the connection the Lambda consumes, as pointQueueHandlersAtSqs gives it');
    }

    protected function withoutRouting($app): void
    {
        $this->routed = false;
    }

    private function routeNothing($app): void
    {
        // No router: the queue Lambdas consume queue.default, which is not named "sqs".
        $config = $app['config'];
        $connections = $config->get('queue.connections');
        $connections['jobs-sqs'] = $connections['sqs'];
        unset($connections['sqs']);
        $config->set('queue.connections', $connections);
        $config->set('queue.default', 'jobs-sqs');
        $config->set('moonrise.queues.routes', null);
    }

    protected function useTheNullDriver($app): void
    {
        $this->failedJobStore = ['driver' => 'null'];
    }

    protected function useTheFileDriver($app): void
    {
        $this->failedJobStore = ['driver' => 'file', 'path' => sys_get_temp_dir().'/moonrise-dead-letters-'.bin2hex(random_bytes(4)).'.json'];
    }

    private function deadLetter(string $queue, string $messageId, string $body, int $receives = 5): void
    {
        $this->sqsInbox[self::PREFIX."{$queue}-dlq"][] = ['MessageId' => $messageId, 'ReceiptHandle' => "receipt-{$messageId}", 'Body' => $body, 'Attributes' => ['ApproximateReceiveCount' => (string) $receives]];
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    private function collect(array $options = [], bool $expectSuccess = true): array
    {
        $exit = Artisan::call('moonrise:dead-letters', ['action' => 'collect', '--json' => true, ...$options]);
        $output = (string) Artisan::output();

        $this->assertSame(! $expectSuccess, $exit !== 0, $output);

        return (array) json_decode($output, true);
    }
}
