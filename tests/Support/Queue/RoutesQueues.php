<?php

// Test helper for M5's routing tests: the "moonrise" router as the default connection over three real transports.
//   - sqs: a real SqsQueue whose client answers locally and records every call (no request leaves the process);
//   - redis: the local Redis (database MOONRISE_TEST_REDIS_DATABASE or 13), under a prefix of this test's own;
//   - database: the in-memory sqlite connection, with the jobs and job_batches tables.

namespace Moonrise\Runtime\Tests\Support\Queue;

use Aws\CommandInterface;
use Aws\Exception\AwsException;
use Aws\Result;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Queue\Attributes\Queue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Schema;
use Moonrise\Runtime\Tests\Support\Lambda\ThrowingJobHandler;
use Moonrise\Runtime\Tests\Support\RedisServer;

trait RoutesQueues
{
    /** @var list<array{name: string, args: array<string, mixed>}> */
    protected array $sqsCalls = [];

    /** @var array<string, list<array<string, mixed>>> queue URL => messages ReceiveMessage hands out until deleted */
    protected array $sqsInbox = [];

    /** @var (\Closure(array<string, mixed>): void)|null runs at each DeleteMessage; may throw to fail it */
    protected ?\Closure $onSqsDelete = null;

    protected string $redisPrefix = '';

    /** The routes the tests place by, as the compiler writes MOONRISE_QUEUE_ROUTES. */
    protected static function routes(): array
    {
        return [
            'routes' => [
                'openai-chat' => ['connection' => 'sqs', 'queue' => 'moonrise-t-openai-chat'],
                'default' => 'redis',
                'reports' => ['connection' => 'database', 'queue' => 'reports-db'],
            ],
            'fallback' => null,
        ];
    }

    protected function useRoutedQueues($app): void
    {
        $this->redisPrefix = 'moonrise-test-'.bin2hex(random_bytes(6)).':';
        $config = $app['config'];

        $config->set('cache.default', 'array');
        $config->set('database.redis.client', 'phpredis');
        $config->set('database.redis.options', ['prefix' => $this->redisPrefix]);
        $config->set('database.redis.default', ['host' => '127.0.0.1', 'port' => 6379, 'database' => (int) (getenv('MOONRISE_TEST_REDIS_DATABASE') ?: 13)]);
        $config->set('queue.default', 'moonrise');
        $config->set('queue.failed', ['driver' => 'null']);
        $config->set('queue.batching', ['database' => 'testing', 'table' => 'job_batches']);
        $config->set('queue.connections.redis', ['driver' => 'redis', 'connection' => 'default', 'queue' => 'default', 'retry_after' => 90, 'block_for' => null]);
        $config->set('queue.connections.database', ['driver' => 'database', 'connection' => 'testing', 'table' => 'jobs', 'queue' => 'default', 'retry_after' => 90]);
        $config->set('queue.connections.sqs', [
            'driver' => 'sqs', 'key' => 'test', 'secret' => 'test', 'region' => 'us-east-2',
            'prefix' => 'https://sqs.us-east-2.amazonaws.com/123456789012', 'queue' => 'moonrise-t-default',
            'handler' => fn (CommandInterface $command): PromiseInterface => $this->answerSqs($command),
        ]);
        $config->set('moonrise.queues.routes', json_encode(static::routes()));
    }

    protected function createQueueTables(): void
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

    /**
     * A new release's processes build the router afresh from their routes; QueueManager offers no way to drop a
     * connection it has cached, so the test drops it the same way.
     */
    protected function forgetTheRouterConnection(): void
    {
        (function (): void {
            unset($this->connections['moonrise']);
        })->call($this->app['queue']);
    }

    /** Laravel 13's job attributes (#[Queue], #[Delay]); Laravel 12 has none. */
    protected function requireQueueAttributes(): void
    {
        if (! class_exists(Queue::class)) {
            $this->markTestSkipped('Laravel 12 has no queue attributes.');
        }
    }

    /** failed_jobs, for the database-uuids store a test configures. */
    protected function createFailedJobsTable(): void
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

    /**
     * A raw job payload that fails on its one try.
     *
     * @param  array<string, mixed>  $extra
     */
    protected static function failingPayload(string $uuid, array $extra = []): string
    {
        return json_encode(['uuid' => $uuid, 'displayName' => ThrowingJobHandler::class, 'job' => ThrowingJobHandler::class.'@fire', 'maxTries' => 1, 'attempts' => 0, 'data' => [], ...$extra]);
    }

    /** The failed_jobs rows, oldest first. */
    protected function failedRows(): array
    {
        return DB::table('failed_jobs')->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all();
    }

    protected function requireRedis(): void
    {
        if (! RedisServer::isAvailable()) {
            $this->markTestSkipped('Needs the local Redis at 127.0.0.1:6379.');
        }
    }

    protected function forgetRedisKeys(): void
    {
        if ($this->redisPrefix === '' || ! RedisServer::isAvailable()) {
            return;
        }

        $redis = new \Redis;
        $redis->connect('127.0.0.1', 6379, 0.5);
        $redis->select((int) (getenv('MOONRISE_TEST_REDIS_DATABASE') ?: 13));

        foreach ($redis->keys($this->redisPrefix.'*') ?: [] as $key) {
            $redis->del($key);
        }
    }

    /** @return list<array<string, mixed>> the payloads waiting on a Redis queue */
    protected function redisPayloads(string $queue): array
    {
        return array_map(fn (string $payload): array => json_decode($payload, true), Redis::connection()->lrange("queues:{$queue}", 0, -1));
    }

    /** @return list<array<string, mixed>> the payloads waiting on a database queue */
    protected function databasePayloads(string $queue): array
    {
        return DB::table('jobs')->where('queue', $queue)->orderBy('id')->pluck('payload')->map(fn (string $payload): array => json_decode($payload, true))->all();
    }

    /** @return list<array<string, mixed>> every SQS message body sent, single or batched */
    protected function sqsPayloads(): array
    {
        $bodies = [];

        foreach ($this->sqsCalls as $call) {
            if ($call['name'] === 'SendMessage') {
                $bodies[] = $call['args']['MessageBody'];
            }

            if ($call['name'] === 'SendMessageBatch') {
                array_push($bodies, ...array_column($call['args']['Entries'], 'MessageBody'));
            }
        }

        return array_map(fn (string $body): array => json_decode($body, true), $bodies);
    }

    private function answerSqs(CommandInterface $command): PromiseInterface
    {
        $this->sqsCalls[] = ['name' => $command->getName(), 'args' => $command->toArray()];

        if ($command->getName() === 'ReceiveMessage') {
            return Create::promiseFor(new Result(['Messages' => array_slice($this->sqsInbox[$command['QueueUrl']] ?? [], 0, (int) ($command['MaxNumberOfMessages'] ?? 1))]));
        }

        if ($command->getName() === 'DeleteMessage') {
            if ($this->onSqsDelete !== null) {
                try {
                    ($this->onSqsDelete)($command->toArray());
                } catch (\Throwable $failure) {
                    return Create::rejectionFor(new AwsException($failure->getMessage(), $command));
                }
            }

            $this->sqsInbox[$command['QueueUrl']] = array_values(array_filter($this->sqsInbox[$command['QueueUrl']] ?? [], fn (array $message): bool => $message['ReceiptHandle'] !== $command['ReceiptHandle']));

            return Create::promiseFor(new Result([]));
        }

        if ($command->getName() === 'SendMessageBatch') {
            $successful = array_map(fn (array $entry): array => ['Id' => $entry['Id'], 'MessageId' => 'm-'.$entry['Id'], 'MD5OfMessageBody' => md5($entry['MessageBody'])], $command['Entries']);

            return Create::promiseFor(new Result(['Successful' => $successful, 'Failed' => []]));
        }

        return Create::promiseFor(new Result(['MessageId' => 'm-'.count($this->sqsCalls)]));
    }
}
