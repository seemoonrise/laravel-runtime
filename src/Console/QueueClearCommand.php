<?php

// `php artisan moonrise:queue-clear {resource} --connection=... [--queue=...] [--old=...]` (R-MD-5): a release runs it
// before any worker starts on a restored database or cache, when the person chose "Start with an empty queue", so the
// jobs the snapshot brought along never run a second time. It runs with the release's own configuration and empties,
// on the store {resource} names (its named binding, database.connections.{resource} or database.redis.{resource}) only:
//   a database queue connection's table (every row, whatever queue names they hold), and from the batches table
//   (queue.batching, when it lives in that database) only the batches not finished whose jobs it deleted, read from
//   each job's own serialized command (Batchable's batchId); a finished batch is kept, and so is the batch of a job
//   whose command is encrypted (it cannot say its batch: counted as jobsUnreadable). failed_jobs is kept and counted;
//   a redis queue connection's default queue and each --queue, with their delayed and reserved jobs (Laravel's own
//   RedisQueue::clear). Horizon's own records (horizon:*) are left: its dashboard may list the deleted jobs as pending
//   until Horizon trims them.
// --old names the store the queue connections leave (the old default): its queue is counted, never touched (no worker
// drains it once the queue moves), null when this workload has no binding for it.
// Every connection is checked before anything is deleted: one whose jobs live anywhere but on that store refuses the
// whole run, deleting nothing. Run again (a release retried after a successful clear, before anything switched), it
// empties again: nothing ran on the store in between but the deploy commands, whose own jobs are queued again by them.
// It prints one line for the release to read (names and counts only, never a value):
//   {"moonrise":"queue-clear","resource":"database-restored","outcome":"cleared","connections":"leads-database","jobs":3,"batches":1,"jobsUnreadable":0,"failedKept":0,"oldResource":"database","oldPending":2}
//   {"moonrise":"queue-clear","resource":"database-restored","outcome":"refused","reason":"..."}
// exiting 0, or EXIT_REFUSED.

namespace Moonrise\Runtime\Console;

use Illuminate\Console\Command;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Queue\RedisQueue;
use Illuminate\Redis\RedisManager;
use Illuminate\Support\ConfigurationUrlParser;
use Moonrise\Runtime\Logging\LogLine;
use RuntimeException;

final class QueueClearCommand extends Command
{
    /** EX_CONFIG: nothing was deleted. */
    public const int EXIT_REFUSED = 78;

    protected $signature = 'moonrise:queue-clear
                            {resource : The restored store\'s key, as its binding names it}
                            {--connection=* : A database or redis queue connection whose jobs live on that store}
                            {--queue=* : A further Redis queue to empty (each connection\'s default queue always is)}
                            {--old= : The store the queue connections leave, whose queued jobs are counted, never touched}';

    protected $description = 'Empty the queue a restored database or cache brought from its snapshot, before any worker starts on it';

    public function handle(Config $config, ConnectionResolverInterface $databases, RedisManager $redis, LogLine $log): int
    {
        $resource = (string) $this->argument('resource');
        $connections = array_values(array_unique(array_map('strval', (array) $this->option('connection'))));

        try {
            $plan = $this->planned($config, $databases, $resource, $connections);
        } catch (RuntimeException $refused) {
            $this->error($refused->getMessage());
            $log->write('queue-clear', ['resource' => $resource, 'outcome' => 'refused', 'reason' => $refused->getMessage()]);

            return self::EXIT_REFUSED;
        }

        $jobs = 0;
        $batchIds = [];
        $unreadable = 0;

        foreach ($plan['tables'] as [$connection, $table]) {
            [$deleted, $ids, $unread] = $this->emptied($databases, $connection, $table);
            $jobs += $deleted;
            $batchIds = [...$batchIds, ...$ids];
            $unreadable += $unread;
        }

        foreach ($plan['redis'] as [$name, $queues]) {
            $queue = new RedisQueue($redis, 'default', $name);

            foreach ($queues as $each) {
                $jobs += (int) $queue->clear($each);
            }
        }

        $batches = $plan['batches'] === null ? null : $this->unfinishedBatchesRemoved($databases, $plan['batches'][0], $plan['batches'][1], array_values(array_unique($batchIds)));
        $failed = $plan['failed'] === null ? null : $this->counted($databases, ...$plan['failed']);
        $old = $this->option('old') === null ? null : (string) $this->option('old');
        $oldPending = $old === null ? null : $this->pendingOn($config, $databases, $redis, $old, $plan);

        $log->write('queue-clear', ['resource' => $resource, 'outcome' => 'cleared', 'connections' => implode(',', $connections), 'jobs' => $jobs, 'batches' => $batches, 'jobsUnreadable' => $plan['tables'] === [] ? null : $unreadable, 'failedKept' => $failed, 'oldResource' => $old, 'oldPending' => $oldPending]);
        $this->info("Emptied the queue {$resource} brought from its snapshot: {$jobs} jobs".($batches === null ? '' : ", {$batches} unfinished batches").' deleted'.($failed === null ? '.' : "; {$failed} failed jobs kept."));

        return self::SUCCESS;
    }

    /**
     * What to empty, every connection checked first, so a refusal deletes nothing.
     *
     * @param  list<string>  $connections
     * @return array{tables: list<array{string, string}>, redis: list<array{string, list<string>}>, batches: array{string, string}|null, failed: array{string, string}|null}
     *
     * @throws RuntimeException naming why nothing is emptied
     */
    private function planned(Config $config, ConnectionResolverInterface $databases, string $resource, array $connections): array
    {
        if ($connections === []) {
            throw new RuntimeException('name at least one queue connection');
        }

        $tables = [];
        $redis = [];
        $extraQueues = array_values(array_unique(array_map('strval', (array) $this->option('queue'))));

        foreach ($connections as $name) {
            $queue = $config->get("queue.connections.{$name}");

            if (! is_array($queue)) {
                throw new RuntimeException("the app has no queue connection {$name}");
            }

            $driver = (string) ($queue['driver'] ?? '');

            if ($driver === 'database') {
                $connection = (string) ($queue['connection'] ?? $config->get('database.default'));
                $this->ensureSameDatabase($config, $databases, $resource, $connection, "the queue connection {$name} keeps its jobs on the database connection {$connection}, which is not {$resource}");
                $tables[$connection.'|'.($queue['table'] ?? 'jobs')] = [$connection, (string) ($queue['table'] ?? 'jobs')];

                continue;
            }

            if ($driver === 'redis') {
                $connection = (string) ($queue['connection'] ?? 'default');
                $this->ensureSameRedis($config, $resource, $connection, "the queue connection {$name} keeps its jobs on the Redis connection {$connection}, which is not {$resource}");
                $redis[] = [$connection, array_values(array_unique([(string) ($queue['queue'] ?? 'default'), ...$extraQueues]))];

                continue;
            }

            throw new RuntimeException("the queue connection {$name} uses the {$driver} driver: only database and redis queues are emptied");
        }

        return [
            'tables' => array_values($tables),
            'redis' => $redis,
            'batches' => $tables === [] ? null : $this->onTheStore($config, $databases, $resource, 'queue.batching', 'job_batches'),
            'failed' => $tables === [] ? null : $this->onTheStore($config, $databases, $resource, 'queue.failed', 'failed_jobs'),
        ];
    }

    /**
     * The batches (or failed jobs) table, when the app keeps it in the restored database; null when it is elsewhere.
     *
     * @return array{string, string}|null
     */
    private function onTheStore(Config $config, ConnectionResolverInterface $databases, string $resource, string $key, string $table): ?array
    {
        $connection = (string) ($config->get("{$key}.database") ?? $config->get('database.default'));

        if (! is_array($config->get("database.connections.{$connection}")) || $this->addressOf($databases, $connection) !== $this->addressOf($databases, $resource)) {
            return null;
        }

        return [$connection, (string) ($config->get("{$key}.table") ?? $table)];
    }

    /**
     * @throws RuntimeException
     */
    private function ensureSameDatabase(Config $config, ConnectionResolverInterface $databases, string $resource, string $connection, string $otherwise): void
    {
        if (! is_array($config->get("database.connections.{$resource}"))) {
            throw new RuntimeException("this workload has no binding for {$resource}");
        }

        if (! is_array($config->get("database.connections.{$connection}")) || $this->addressOf($databases, $connection) !== $this->addressOf($databases, $resource)) {
            throw new RuntimeException($otherwise);
        }
    }

    /**
     * Where a connection reaches, as Laravel resolved it (a url parsed into its parts): never connected to here.
     *
     * @return array{string, string, string, string}
     */
    private function addressOf(ConnectionResolverInterface $databases, string $connection): array
    {
        $resolved = $databases->connection($connection);

        return [$resolved->getDriverName(), (string) $resolved->getConfig('host'), (string) $resolved->getConfig('port'), (string) $resolved->getConfig('database')];
    }

    /**
     * @throws RuntimeException
     */
    private function ensureSameRedis(Config $config, string $resource, string $connection, string $otherwise): void
    {
        $binding = $config->get("database.redis.{$resource}");

        if (! is_array($binding)) {
            throw new RuntimeException("this workload has no binding for {$resource}");
        }

        $used = $config->get("database.redis.{$connection}");

        if (! is_array($used) || self::redisAddressOf($used) !== self::redisAddressOf($binding)) {
            throw new RuntimeException($otherwise);
        }
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array{string, string, string}
     */
    private static function redisAddressOf(array $config): array
    {
        $parsed = (new ConfigurationUrlParser)->parseConfiguration($config);

        return [(string) ($parsed['host'] ?? '127.0.0.1'), (string) ($parsed['port'] ?? 6379), (string) ($parsed['database'] ?? 0)];
    }

    /**
     * Every row of the table deleted, after reading which batch each belonged to (Batchable's public batchId in its
     * serialized command); a command that is not serialized plainly (encrypted) cannot say, and is counted.
     *
     * @return array{int, list<string>, int} the rows deleted, their batches, and the rows whose batch could not be read
     */
    private function emptied(ConnectionResolverInterface $databases, string $connection, string $table): array
    {
        $database = $databases->connection($connection);

        if (! $database->getSchemaBuilder()->hasTable($table)) {
            return [0, [], 0];
        }

        $ids = [];
        $unreadable = 0;

        foreach ($database->table($table)->select(['id', 'payload'])->lazyById(500) as $row) {
            $command = json_decode((string) $row->payload, true)['data']['command'] ?? null;

            if (! is_string($command) || ! str_starts_with($command, 'O:')) {
                $unreadable += is_string($command) ? 1 : 0;

                continue;
            }

            if (preg_match('/s:7:"batchId";s:\d+:"([^"]+)"/', $command, $found) === 1) {
                $ids[] = $found[1];
            }
        }

        return [$database->table($table)->delete(), $ids, $unreadable];
    }

    /**
     * The batches not finished that a deleted job belonged to; finished ones are history and stay.
     *
     * @param  list<string>  $ids
     */
    private function unfinishedBatchesRemoved(ConnectionResolverInterface $databases, string $connection, string $table, array $ids): int
    {
        $database = $databases->connection($connection);

        if ($ids === [] || ! $database->getSchemaBuilder()->hasTable($table)) {
            return 0;
        }

        $removed = 0;

        foreach (array_chunk($ids, 500) as $chunk) {
            $removed += $database->table($table)->whereIn('id', $chunk)->whereNull('finished_at')->delete();
        }

        return $removed;
    }

    /**
     * The jobs still queued on the store the connections leave, counted with the same tables and queues; null when
     * this workload has no binding for it.
     *
     * @param  array{tables: list<array{string, string}>, redis: list<array{string, list<string>}>, batches: mixed, failed: mixed}  $plan
     */
    private function pendingOn(Config $config, ConnectionResolverInterface $databases, RedisManager $redis, string $old, array $plan): ?int
    {
        $pending = 0;

        if ($plan['tables'] !== []) {
            if (! is_array($config->get("database.connections.{$old}"))) {
                return null;
            }

            foreach (array_unique(array_map(fn (array $pair): string => $pair[1], $plan['tables'])) as $table) {
                $pending += $this->counted($databases, $old, $table);
            }
        }

        if ($plan['redis'] !== []) {
            if (! is_array($config->get("database.redis.{$old}"))) {
                return null;
            }

            $queue = new RedisQueue($redis, 'default', $old);

            foreach (array_unique(array_merge(...array_map(fn (array $each): array => $each[1], $plan['redis']))) as $name) {
                $pending += (int) $queue->size($name);
            }
        }

        return $pending;
    }

    private function counted(ConnectionResolverInterface $databases, string $connection, string $table): int
    {
        $database = $databases->connection($connection);

        return $database->getSchemaBuilder()->hasTable($table) ? $database->table($table)->count() : 0;
    }
}
