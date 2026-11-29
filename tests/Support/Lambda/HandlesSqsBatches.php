<?php

// Test helper for Moonrise's queue Lambda handler: Bref's environment (LAMBDA_TASK_ROOT), an SQS connection whose client records every call and can be told to fail operations, the failed_jobs table on the in-memory database (database-uuids), records shaped as Lambda delivers them, and handle() as Lambda calls it, with a chosen remaining time.

namespace Moonrise\Runtime\Tests\Support\Lambda;

use Aws\CommandInterface;
use Aws\Exception\AwsException;
use Aws\Result;
use Aws\Sqs\SqsClient;
use Bref\Context\Context;
use Bref\LaravelBridge\BrefServiceProvider;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Moonrise\Runtime\Lambda\QueueHandler;
use Moonrise\Runtime\MoonriseServiceProvider;
use ReflectionProperty;

trait HandlesSqsBatches
{
    /** @var list<array{name: string, args: array<string, mixed>}> */
    protected array $sqsCalls = [];

    /** @var list<string> SQS operations that fail. */
    protected array $failingSqs = [];

    /**
     * queue.failed. A test's #[DefineEnvironment] method runs before defineEnvironment(), so it changes this rather
     * than the config.
     *
     * @var array<string, string>
     */
    protected array $failedJobStore = ['driver' => 'database-uuids', 'database' => 'testing', 'table' => 'failed_jobs'];

    /** Call from the test's own setUp(), in place of parent::setUp(). */
    protected function setUpLambda(): void
    {
        $_SERVER['LAMBDA_TASK_ROOT'] = '/var/task';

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

    protected function tearDown(): void
    {
        $this->tearDownLambda();
    }

    protected function tearDownLambda(): void
    {
        parent::tearDown();

        unset($_SERVER['LAMBDA_TASK_ROOT']);
    }

    protected function getPackageProviders($app): array
    {
        return [MoonriseServiceProvider::class, BrefServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('queue.default', 'sqs');
        $app['config']->set('queue.connections.sqs', [
            'driver' => 'sqs', 'key' => 'test', 'secret' => 'test', 'region' => 'us-east-2',
            'prefix' => 'https://sqs.us-east-2.amazonaws.com/424242424242', 'queue' => 'moonrise-m0-lambda-jobs',
            'handler' => fn (CommandInterface $command) => $this->answerSqs($command),
        ]);
        $app['config']->set('queue.failed', $this->failedJobStore);
    }

    /**
     * @param  list<array<string, mixed>>  $records
     * @return array<string, mixed>|null
     */
    protected function handle(array $records, int $remainingMs = 60_000, ?QueueHandler $handler = null): ?array
    {
        $handler ??= $this->app->make(QueueHandler::class);
        (new ReflectionProperty($handler, 'sqs'))->setValue($handler, $this->recordingSqsClient());

        return $handler->handle(['Records' => $records], new Context('request-1', (int) (microtime(true) * 1000) + $remainingMs, 'arn:aws:lambda:us-east-2:424242424242:function:moonrise-m0-queue', 'trace-1'));
    }

    /**
     * A record as Lambda delivers it.
     *
     * @param  array<string, mixed>  $payload  merged over a raw job payload for $handlerClass
     * @return array<string, mixed>
     */
    protected function record(string $messageId, string $handlerClass, int $receives = 1, array $payload = []): array
    {
        $body = json_encode(['uuid' => "uuid-{$messageId}", 'displayName' => $handlerClass, 'job' => $handlerClass.'@fire', 'maxTries' => 3, 'attempts' => 0, 'data' => [], ...$payload]);

        return [
            'messageId' => $messageId,
            'receiptHandle' => "receipt-{$messageId}",
            'body' => $body,
            'attributes' => ['ApproximateReceiveCount' => (string) $receives, 'SentTimestamp' => '1792651800000', 'SenderId' => 'x', 'ApproximateFirstReceiveTimestamp' => '1792651800000'],
            'messageAttributes' => [],
            'md5OfBody' => md5($body),
            'eventSource' => 'aws:sqs',
            'eventSourceARN' => 'arn:aws:sqs:us-east-2:424242424242:moonrise-m0-lambda-jobs',
            'awsRegion' => 'us-east-2',
        ];
    }

    /** @return list<string> the SQS operations called, in order */
    protected function sqsOperations(): array
    {
        return array_column($this->sqsCalls, 'name');
    }

    /** @return list<array<string, mixed>> the bodies the handler re-sent */
    protected function resentPayloads(): array
    {
        return array_map(fn (array $call): array => json_decode($call['args']['MessageBody'], true), array_values(array_filter($this->sqsCalls, fn (array $call): bool => $call['name'] === 'SendMessage')));
    }

    protected function failedJobCount(): int
    {
        return DB::table('failed_jobs')->count();
    }

    private function recordingSqsClient(): SqsClient
    {
        return new SqsClient([
            'region' => 'us-east-2',
            'version' => 'latest',
            'credentials' => ['key' => 'test', 'secret' => 'test'],
            'handler' => fn (CommandInterface $command) => $this->answerSqs($command),
        ]);
    }

    /** Records the call; fails the operations the test named. */
    private function answerSqs(CommandInterface $command): PromiseInterface
    {
        $this->sqsCalls[] = ['name' => $command->getName(), 'args' => $command->toArray()];

        if (in_array($command->getName(), $this->failingSqs, true)) {
            return Create::rejectionFor(new AwsException('Throttled', $command));
        }

        return Create::promiseFor(new Result(['MessageId' => 'm-'.count($this->sqsCalls)]));
    }
}
