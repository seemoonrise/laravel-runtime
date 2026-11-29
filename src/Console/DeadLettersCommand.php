<?php

// `php artisan moonrise:dead-letters collect [--limit=100] [--json]` (M5-D5): moves up to --limit dead letters from the DLQs of every SQS queue in MOONRISE_QUEUE_INVENTORY into the failed-job store (DeadLetterCollector), recording each before deleting it. Refused unless failures are kept in the database-uuids store (null keeps nothing, file dies with the instance) and the queue Lambdas' connection is SQS.

namespace Moonrise\Runtime\Console;

use Illuminate\Console\Command;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Queue\SqsQueue;
use Moonrise\Runtime\Queue\DeadLetterCollector;
use Moonrise\Runtime\Queue\GenerationAwareFailedJobProvider;
use Moonrise\Runtime\Queue\LambdaQueueConnection;
use Moonrise\Runtime\Queue\QueueRoutes;

final class DeadLettersCommand extends Command
{
    protected $signature = 'moonrise:dead-letters
                            {action : collect}
                            {--limit=100 : The most dead letters to collect}
                            {--json : Print JSON}';

    protected $description = 'Collect the environment\'s dead letters into its failed jobs';

    public function handle(): int
    {
        $failer = $this->laravel['queue.failer'];

        if ($this->argument('action') !== 'collect') {
            $this->error('Moonrise: the action is collect.');

            return self::INVALID;
        }

        if (! $failer instanceof GenerationAwareFailedJobProvider) {
            $this->error('Moonrise: dead letters are collected only into the database-uuids failed-job store; null keeps nothing and file dies with the instance, so nothing was taken off a DLQ.');

            return self::FAILURE;
        }

        if (! $failer->commitsAtOnce()) {
            $this->error('Moonrise: dead letters are not collected inside an open database transaction: a row that could still be rolled back must never let its message go.');

            return self::FAILURE;
        }

        $connection = LambdaQueueConnection::name($this->laravel['config']);
        $sqs = $this->laravel['queue']->connection($connection);

        if (! $sqs instanceof SqsQueue) {
            $this->error("Moonrise: dead letters are collected through the SQS connection [{$connection}], which is not SQS.");

            return self::FAILURE;
        }

        $queues = QueueRoutes::fromConfig($this->laravel['config'])->consumedSqsQueues();
        $summary = (new DeadLetterCollector($failer, $sqs, $connection, $queues, $this->laravel->make(ExceptionHandler::class)))->collect(max(1, (int) $this->option('limit')));

        $this->option('json')
            ? $this->line(json_encode($summary, JSON_UNESCAPED_SLASHES))
            : $this->line("{$summary['collected']} dead letter(s) collected, {$summary['quarantined']} unreadable, {$summary['failed']} left for the next collection.");

        return $summary['failed'] === 0 ? self::SUCCESS : self::FAILURE;
    }
}
