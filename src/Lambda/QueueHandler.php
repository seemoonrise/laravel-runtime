<?php

// The handler for queue Lambdas (the function's command). It is Bref's SQS handler with these changes:
//   - it builds Moonrise's SqsJob: attempts count SQS receives, retries never delete a message they could not re-send,
//     and a failure keeps its message until the failure is recorded durably (M5-D4);
//   - each record is settled as its outcome demands: deleted once done or once its failure is recorded; otherwise
//     (a retry that could not be re-sent, a failure the store did not take) reported as a batch-item failure, so the
//     SQS event source mapping leaves it in SQS for another delivery (the mapping must have ReportBatchItemFailures);
//   - a job gets at most the invocation's remaining time minus a margin (Worker), and a record left with no time is
//     never started;
//   - tries and backoff come from MOONRISE_QUEUE_WORK_OPTIONS (without it Bref's 3 tries and no backoff stay); sleep
//     and memory mean nothing on Lambda and stop the cold start;
//   - every attempt writes job lines naming the function, its version, the invocation and the logical queue;
//   - the queue connection and its SQS client are resolved at the first record, so a warm-up (an empty batch) needs
//     neither;
//   - a body that is not a job (not a JSON object naming one) is never run, rewritten or deleted;
//   - a connection with Laravel 13's overflow storage stops the cold start (pointers wait for M6);
//   - FIFO queues are refused: retries re-send a message behind later ones, so ordering can't be kept.
// resetLaravel is copied from bref/laravel-bridge 3.1.4 (MIT), where it is private.

namespace Moonrise\Runtime\Lambda;

use Aws\Sqs\SqsClient;
use Bref\Context\Context;
use Bref\Event\Sqs\SqsEvent;
use Bref\Event\Sqs\SqsRecord;
use Bref\LaravelBridge\MaintenanceMode;
use Bref\LaravelBridge\Queue\QueueHandler as BrefQueueHandler;
use Illuminate\Container\Container;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Queue\Events\JobAttempted;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\QueueManager;
use Illuminate\Queue\SqsQueue;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\Facade;
use InvalidArgumentException;
use LogicException;
use Moonrise\Runtime\Logging\LogLine;
use Moonrise\Runtime\Queue\JobLines;
use Moonrise\Runtime\Queue\LinedCallQueuedHandler;
use Moonrise\Runtime\Queue\QueueWorkOptions;
use RuntimeException;
use Throwable;

class QueueHandler extends BrefQueueHandler
{
    /** Bref's defaults, kept when the compiler writes no options. */
    private const int DEFAULT_TRIES = 3;

    private const int DEFAULT_BACKOFF = 0;

    /** Lambda gives the function its memory; Bref's worker keeps the same ceiling. */
    private const int MEMORY_MB = 512;

    /** @var array{tries: int, backoff: string} */
    private array $workOptions;

    private LambdaIdentity $identity;

    /**
     * Bref's constructor resolves the queue connection at once; this one waits for the first record.
     */
    public function __construct(Container $container, Dispatcher $events, ExceptionHandler $exceptions, string $connection)
    {
        $this->container = $container;
        $this->events = $events;
        $this->exceptions = $exceptions;
        $this->connection = $connection;

        $config = $container->make(Config::class);
        self::refuseOverflowStorage($config, $connection);
        $this->workOptions = self::workOptions($config->get('moonrise.worker.queue_work_options'));
        $this->identity = LambdaIdentity::fromConfig($config);
        $this->writeJobLines($config);
    }

    public function handleSqs(SqsEvent $event, Context $context): void
    {
        $this->identity->startInvocation($context->getAwsRequestId());
        $records = $event->getRecords();

        if ($records === []) {
            return;
        }

        $this->refuseFifoQueues($records);
        $worker = $this->worker();

        foreach ($records as $sqsRecord) {
            $this->runRecord($worker, $sqsRecord, $context);
        }
    }

    protected function marshalJob(SqsRecord $sqsRecord): SqsJob
    {
        $message = [
            'MessageId' => $sqsRecord->getMessageId(),
            'ReceiptHandle' => $sqsRecord->getReceiptHandle(),
            'Body' => $sqsRecord->getBody(),
            'Attributes' => $sqsRecord->toArray()['attributes'],
            'MessageAttributes' => $sqsRecord->getMessageAttributes(),
        ];

        return new SqsJob($this->container, $this->sqs(), $message, $this->connection, $sqsRecord->getQueueUrl());
    }

    private function runRecord(Worker $worker, SqsRecord $sqsRecord, Context $context): void
    {
        if (! self::isReadable($sqsRecord->getBody())) {
            $this->markAsFailed($sqsRecord);

            return;
        }

        $timeout = $this->jobTimeout($context->getRemainingTimeInMillis());

        if ($timeout < 1) {
            $this->markAsFailed($sqsRecord);

            return;
        }

        $job = $this->marshalJob($sqsRecord);
        $worker->runCappedSqsJob($job, $this->connection, $this->workerOptions($timeout), $this->settlement($job, $sqsRecord));
    }

    /**
     * A body Laravel can run is a JSON object naming its job. Anything else would fail to resolve, and the retry path
     * would re-send a rewritten body and delete the original: it is left untouched for SQS, and so for the DLQ.
     */
    private static function isReadable(string $body): bool
    {
        $payload = json_decode($body, true);

        return is_array($payload) && is_string($payload['job'] ?? null) && $payload['job'] !== '';
    }

    /** Seconds the job may run: what is left of the invocation, less the margin it needs to record and settle. */
    private function jobTimeout(int $remainingMs): int
    {
        $margin = (int) $this->container->make(Config::class)->get('moonrise.lambda.job_time_margin_seconds', 10);

        return intdiv(max($remainingMs, 0), 1000) - $margin;
    }

    /**
     * Settles the record once, whether the job ran to its end or its time ran out. A job whose time ran out and that
     * Laravel did not fail is unfinished: its message stays for SQS to deliver again (the next delivery counts it).
     */
    private function settlement(SqsJob $job, SqsRecord $sqsRecord): \Closure
    {
        $settled = false;

        return function (bool $timedOut) use ($job, $sqsRecord, &$settled): void {
            if ($settled) {
                return;
            }

            $settled = true;
            $this->settle($job, $sqsRecord, $timedOut);
        };
    }

    private function settle(SqsJob $job, SqsRecord $sqsRecord, bool $timedOut): void
    {
        if ($job->replacementFailed() || ($timedOut && ! $job->hasFailed())) {
            $this->markAsFailed($sqsRecord);

            return;
        }

        if ($job->hasFailed()) {
            $this->settleFailure($job, $sqsRecord);

            return;
        }

        if (! $job->isDeleted()) {
            $job->delete();
        }
    }

    /** A recorded failure's message is deleted; one the store did not take comes back from SQS. */
    private function settleFailure(SqsJob $job, SqsRecord $sqsRecord): void
    {
        if (! $job->failureRecorded()) {
            $this->markAsFailed($sqsRecord);

            return;
        }

        try {
            $job->acknowledgeFailure();
        } catch (Throwable $failure) {
            $this->exceptions->report($failure);
            $this->markAsFailed($sqsRecord);
        }
    }

    private function workerOptions(int $timeout): WorkerOptions
    {
        $options = [$this->workOptions['backoff'], self::MEMORY_MB, $timeout, 0, $this->workOptions['tries'], false, false, 0, 0];

        if (property_exists(WorkerOptions::class, 'name')) {
            $options = ['default', ...$options];
        }

        return new WorkerOptions(...$options);
    }

    /**
     * Laravel 13 can keep a large payload in its overflow storage and send a pointer. Moonrise's queue Lambda does
     * not read it yet (large payloads come with M6), so such a connection stops the cold start rather than run
     * pointers as jobs.
     */
    private static function refuseOverflowStorage(Config $config, string $connection): void
    {
        if ($config->get("queue.connections.{$connection}.overflow.enabled") === true) {
            throw new InvalidArgumentException("Moonrise: queue Lambdas do not read Laravel's SQS overflow storage yet (large payloads come with M6), so connection [{$connection}] must not enable it.");
        }
    }

    /**
     * @return array{tries: int, backoff: string}
     *
     * @throws InvalidArgumentException when an option Lambda cannot use is set
     */
    private static function workOptions(mixed $json): array
    {
        $options = QueueWorkOptions::parseOptions(is_string($json) ? $json : null);

        foreach (['sleep', 'memory'] as $unusable) {
            if (array_key_exists($unusable, $options)) {
                throw new InvalidArgumentException("Moonrise: MOONRISE_QUEUE_WORK_OPTIONS sets {$unusable}, which a queue Lambda cannot use (SQS hands it batches, and its memory is the function's).");
            }
        }

        return [
            'tries' => (int) ($options['tries'] ?? self::DEFAULT_TRIES),
            'backoff' => implode(',', (array) ($options['backoff'] ?? self::DEFAULT_BACKOFF)),
        ];
    }

    /** This handler's JobLines is the container's too, so LinedCallQueuedHandler marks runs on the same one. */
    private function writeJobLines(Config $config): void
    {
        $release = $config->get('moonrise.release');
        LinedCallQueuedHandler::installUnlessTheAppHasItsOwn($this->container);
        $lines = new JobLines(
            $this->container->make(LogLine::class),
            $this->identity,
            is_numeric($release) ? (int) $release : null,
            $this->identity->requestId(...),
            $this->workOptions['tries'],
            LinedCallQueuedHandler::isInstalledIn($this->container),
        );
        $this->container->instance(JobLines::class, $lines);

        $this->events->listen(JobProcessing::class, fn (JobProcessing $event) => $lines->started($event));
        $this->events->listen(JobAttempted::class, fn (JobAttempted $event) => $lines->finished($event));
    }

    /** @param list<SqsRecord> $records */
    private function refuseFifoQueues(array $records): void
    {
        foreach ($records as $sqsRecord) {
            if (str_ends_with($sqsRecord->getQueueUrl(), '.fifo')) {
                throw new LogicException('Moonrise: FIFO queues are not supported on Lambda yet; their order would not survive retries.');
            }
        }
    }

    /** The SQS client, from the queue connection, resolved at the first record. */
    private function sqs(): SqsClient
    {
        if (isset($this->sqs)) {
            return $this->sqs;
        }

        $queue = $this->container->make(QueueManager::class)->connection($this->connection);

        if (! $queue instanceof SqsQueue) {
            throw new RuntimeException('Default queue connection is not a SQS connection');
        }

        return $this->sqs = $queue->getSqs();
    }

    private function worker(): Worker
    {
        $worker = $this->container->makeWith(Worker::class, [
            'isDownForMaintenance' => fn () => MaintenanceMode::active(),
            'resetScope' => fn () => $this->resetLaravel(),
        ]);

        $worker->setCache($this->container->make(Cache::class));

        return $worker;
    }

    private function resetLaravel(): void
    {
        if (method_exists($this->container['log'], 'flushSharedContext')) {
            $this->container['log']->flushSharedContext();
        }

        if (method_exists($this->container['log'], 'withoutContext')) {
            $this->container['log']->withoutContext();
        }

        if (method_exists($this->container['db'], 'getConnections')) {
            foreach ($this->container['db']->getConnections() as $connection) {
                $connection->resetTotalQueryDuration();
                $connection->allowQueryDurationHandlersToRunAgain();
            }
        }

        $this->container->forgetScopedInstances();

        Facade::clearResolvedInstances();
    }
}
