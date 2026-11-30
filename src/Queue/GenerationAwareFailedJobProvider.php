<?php

// The failed-job store for both targets when the app keeps failures in database-uuids (M5-D6): one row per job uuid, written by an atomic upsert so every failure writer (Lambda's FailureRecorder, and queue:work and Horizon through queue.failer) agrees. A payload carries "moonriseFailureGeneration" (a ULID, so later sorts higher) once Moonrise retried it; none sorts lowest:
//   - no row yet: the failure is inserted;
//   - a row of the same or a newer generation: this failure is already recorded or superseded (a duplicate or a late delivery), so nothing changes;
//   - a row of an older generation: the retried job failed again, so its payload, exception, place and time replace the row's, keeping the uuid that batches count by.
// How (upsert): a new failure is never preceded by a locking read (on InnoDB a locking read of a uuid with no row locks the whole gap around it, and two failures in one gap deadlock and lose a row); one plain read on the write connection decides whether to insert, and a plain insert in its own transaction (a savepoint inside a caller's) refused by a unique key means a row is there. Only a row that is there is locked, by record, for the generation compare. A row gone by its lock is inserted, without reading again, a bounded number of times. A step is tried again only on what fails at once (a deadlock, a serialization failure). A payload without a uuid is left to Laravel's own provider: it has no key to deduplicate by.
// Retries (M5-D6, FailedJobRetry and Moonrise's queue:retry): the pushed payload keeps its uuid and gets a newer generation (withNewGeneration), and after the push the row is forgotten only while it still holds the generation that was retried (forgetIfGeneration), under its row lock, so a retry that already failed again keeps its own failure. While Moonrise's queue:retry runs (whileRetrying), forget() of a job it stamped is that conditional forget.

namespace Moonrise\Runtime\Queue;

use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Queue\Failed\DatabaseUuidFailedJobProvider;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class GenerationAwareFailedJobProvider extends DatabaseUuidFailedJobProvider
{
    public const string GENERATION = 'moonriseFailureGeneration';

    /** How often a failure's row may be missing under its lock after a read or an insert said it was there, before log() throws. */
    private const int ROUNDS = 3;

    /** How often a step runs when it fails at once (a deadlock, a serialization failure), at the top level only. */
    private const int ATTEMPTS = 3;

    /** @var (Closure(string): void)|null runs between a retry's push and its conditional forget (tests only) */
    public static ?Closure $betweenRetryPushAndForget = null;

    /**
     * One frame per queue:retry run in progress, innermost last (one may run inside another, from a listener):
     * uuid => the generation that run retried.
     *
     * @var list<array<string, string|null>>
     */
    private array $retryFrames = [];

    public function log($connection, $queue, $payload, $exception)
    {
        if (self::uuidOf((string) $payload) === null) {
            return parent::log($connection, $queue, $payload, $exception);
        }

        return $this->upsert((string) $connection, (string) $queue, (string) $payload, $exception);
    }

    public function forget($id)
    {
        if (! $this->isRetrying((string) $id)) {
            return parent::forget($id);
        }

        self::afterRetryPush((string) $id);
        $frame = end($this->retryFrames);

        return $this->forgetOnlyAt((string) $id, $frame[(string) $id] ?? null);
    }

    /**
     * Forgets the failure only while it still holds $generation, under its row lock: a retry that failed again
     * since its push has replaced the row with its own failure, which must stay.
     */
    public function forgetIfGeneration(string $uuid, ?string $generation): bool
    {
        self::afterRetryPush($uuid);

        return $this->forgetOnlyAt($uuid, $generation);
    }

    /** Whether the innermost queue:retry run in progress retried this uuid. */
    private function isRetrying(string $uuid): bool
    {
        $frame = end($this->retryFrames);

        return $frame !== false && array_key_exists($uuid, $frame);
    }

    private static function afterRetryPush(string $uuid): void
    {
        if (self::$betweenRetryPushAndForget !== null) {
            (self::$betweenRetryPushAndForget)($uuid);
        }
    }

    private function forgetOnlyAt(string $uuid, ?string $generation): bool
    {
        return $this->inStep(function () use ($uuid, $generation): bool {
            $row = $this->getTable()->where('uuid', $uuid)->lockForUpdate()->first(['payload']);

            if ($row === null || self::generationOf((string) $row->payload) !== $generation) {
                return false;
            }

            return $this->getTable()->where('uuid', $uuid)->delete() > 0;
        });
    }

    /**
     * Runs Laravel's queue:retry with each job it stamps (stampRetry) forgotten conditionally.
     *
     * @template T
     *
     * @param  Closure(): T  $retry
     * @return T
     */
    public function whileRetrying(Closure $retry): mixed
    {
        $this->retryFrames[] = [];

        try {
            return $retry();
        } finally {
            array_pop($this->retryFrames);
        }
    }

    /** The payload queue:retry pushes, with a newer generation; its uuid and old generation are noted for the forget. */
    public function stampRetry(string $payload): string
    {
        $uuid = self::uuidOf($payload);
        $innermost = array_key_last($this->retryFrames);

        if ($innermost !== null && $uuid !== null) {
            $this->retryFrames[$innermost][$uuid] = self::generationOf($payload);
        }

        return self::withNewGeneration($payload);
    }

    /**
     * The payload with a new generation, later than the one it carries even when that came from a process whose
     * clock ran ahead: a ULID, or the old generation extended when the ULID would not sort after it. Its uuid stays,
     * for batches.
     */
    public static function withNewGeneration(string $payload): string
    {
        $decoded = json_decode($payload, true);

        if (! is_array($decoded)) {
            return $payload;
        }

        $previous = is_string($decoded[self::GENERATION] ?? null) ? $decoded[self::GENERATION] : null;
        $fresh = (string) Str::ulid();
        $decoded[self::GENERATION] = self::isNewer($fresh, $previous) ? $fresh : "{$previous}.{$fresh}";

        return json_encode($decoded, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    /** Whether a write now commits at once: inside a caller's transaction it could still be rolled back. */
    public function commitsAtOnce(): bool
    {
        return $this->getTable()->getConnection()->transactionLevel() === 0;
    }

    /** The generation a payload carries, or null before any retry. */
    public static function generationOf(string $payload): ?string
    {
        $generation = json_decode($payload, true)[self::GENERATION] ?? null;

        return is_string($generation) ? $generation : null;
    }

    public static function uuidOf(string $payload): ?string
    {
        $uuid = json_decode($payload, true)['uuid'] ?? null;

        return is_string($uuid) && $uuid !== '' ? $uuid : null;
    }

    /** Whether generation $candidate is later than $recorded (no generation is the earliest). */
    public static function isNewer(?string $candidate, ?string $recorded): bool
    {
        return $candidate !== null && ($recorded === null || strcmp($candidate, $recorded) > 0);
    }

    /**
     * Records the failure by the header's rules. One plain read, on the write connection (a replica can lag behind a
     * forget), says whether a row is there. When none is, a plain insert in its own step; a unique key refusing it
     * means a row is there after all. A row that is there is locked by record and replaced only by a newer
     * generation. A row gone by the time it is locked (forgotten by a retry) is inserted next, without reading again:
     * a read inside a caller's transaction at repeatable read would show the same stale snapshot every time.
     *
     * Insert first, lock only what exists: on InnoDB at repeatable read, a locking read of a uuid with no row locks the
     * gap between its neighbours, two failures in one gap each hold it and wait for the other's (deadlock 1213), and the
     * loser's row was lost. An insert takes only an insert-intention lock, which no other insert waits on. The plain
     * read sends a failure whose row is there straight to its record lock, so a duplicate takes no shared lock on the row
     * before its update lock. The insert is Laravel's plain insert on every engine: a value the column cannot hold fails
     * loudly as before, and only a unique-key refusal (UniqueConstraintViolationException, raised after the step's own
     * transaction or savepoint was rolled back) is read as "a row is there".
     *
     * Inside a caller's transaction (commitsAtOnce() false), each step is a savepoint, a refused insert rolls back only
     * its own savepoint (so the caller's transaction stays usable), a deadlock goes to the caller untried, and the locks
     * last until the caller commits. A new uuid then holds only its own new row where it held the gap before; a row
     * that is there is found by the plain read and locked by record, as before. Only a row committed after the caller's
     * snapshot was taken is missed by the plain read and takes the refused insert's shared lock before the record lock.
     *
     * One hole, as in 0.1.0: Laravel decides whether a nested transaction's error is a deadlock from its QueryException's
     * message, which holds the statement's values. So when this failure's payload or exception text names a deadlock
     * (a job that itself died of one) and its insert is refused as a duplicate inside a caller's transaction, Laravel
     * throws a DeadlockException with no savepoint rolled back, and log() throws it to the caller, whose transaction is
     * then aborted on PostgreSQL. A redelivery of the failure later finds the row by the plain read and goes to the
     * compare.
     */
    private function upsert(string $connection, string $queue, string $payload, Throwable $exception): string
    {
        $uuid = (string) self::uuidOf($payload);
        $values = [
            'connection' => $connection,
            'queue' => $queue,
            'payload' => $payload,
            'exception' => (string) mb_convert_encoding((string) $exception, 'UTF-8'),
            'failed_at' => Date::now(),
        ];

        $insert = ! $this->getTable()->useWritePdo()->where('uuid', $uuid)->exists();
        $refusal = null;

        for ($round = 1; $round <= self::ROUNDS; $round++) {
            if ($insert) {
                $refusal = $this->refusalOfInsert($uuid, $values);

                if ($refusal === null) {
                    return $uuid;
                }
            }

            if ($this->replaceIfNewer($uuid, $payload, $values)) {
                return $uuid;
            }

            $insert = true;
        }

        throw new RuntimeException('Moonrise: the failure of job ['.$uuid.'] was not recorded: '.self::ROUNDS.' times its row lock found no row with its uuid, and its last insert was refused by a unique key (the previous exception). Another unique key on the failed-jobs table may refuse this row.', 0, $refusal);
    }

    /**
     * Inserts the failure's row in its own step. Null when it did; the unique-key refusal when a row is in the way.
     * Any other error goes out as it is.
     *
     * @param  array<string, mixed>  $values
     */
    private function refusalOfInsert(string $uuid, array $values): ?UniqueConstraintViolationException
    {
        try {
            $this->inStep(fn (): bool => $this->getTable()->insert(['uuid' => $uuid, ...$values]));
        } catch (UniqueConstraintViolationException $refusal) {
            return $refusal;
        }

        return null;
    }

    /**
     * Under the row's record lock, replaces it when the failure is of a newer generation. Whether the row was there
     * (the failure is then recorded or superseded); false when it was forgotten since it was seen.
     *
     * @param  array<string, mixed>  $values
     */
    private function replaceIfNewer(string $uuid, string $payload, array $values): bool
    {
        return $this->inStep(function () use ($uuid, $payload, $values): bool {
            $row = $this->getTable()->where('uuid', $uuid)->lockForUpdate()->first(['payload']);

            if ($row === null) {
                return false;
            }

            if (self::isNewer(self::generationOf($payload), self::generationOf((string) $row->payload))) {
                $this->getTable()->where('uuid', $uuid)->update($values);
            }

            return true;
        });
    }

    /**
     * Runs one step in its own transaction (a savepoint inside a caller's). Only what fails at once is run again, at
     * the top level, up to ATTEMPTS times: a deadlock or a serialization failure, where the database gave up on the
     * transaction without waiting. A lock wait timeout has already waited its full time, so it goes out at once, as it
     * did before, and a step never waits three timeouts. Inside a caller's transaction every error goes out at once:
     * Laravel leaves a retry to the outermost transaction, which a deadlock has rolled back.
     *
     * @template T
     *
     * @param  Closure(): T  $step
     * @return T
     */
    private function inStep(Closure $step): mixed
    {
        $connection = $this->getTable()->getConnection();

        for ($attempt = 1; ; $attempt++) {
            try {
                return $connection->transaction($step);
            } catch (Throwable $failure) {
                if ($attempt >= self::ATTEMPTS || $connection->transactionLevel() > 0 || ! self::failsAtOnce($failure)) {
                    throw $failure;
                }
            }
        }
    }

    /**
     * A deadlock or a serialization failure, judged only on the driver's own exception (the innermost of the chain):
     * its SQLSTATE and its own message. Never on Laravel's QueryException round it, whose message holds the statement's
     * values (the payload and the failed job's own exception text), so a job that itself died of a deadlock would make
     * every error of its failure's insert look like one.
     *
     * - SQLSTATE 40001: MySQL's and MariaDB's deadlock (1213), Galera's conflict, PostgreSQL's serialization failure
     *   and SQL Server's deadlock victim (1205); SQLSTATE 40P01: PostgreSQL's deadlock.
     * - MariaDB's "Record has changed since last read in table" (1020, under HY000), which snapshot isolation raises at
     *   once. Taken from Laravel's own list of concurrency errors; not run on a MariaDB.
     *
     * Not a lock wait timeout (MySQL 1205, under HY000) nor SQLite's "database is locked": both come only after a wait.
     */
    private static function failsAtOnce(Throwable $failure): bool
    {
        $driver = $failure;

        while ($driver->getPrevious() !== null) {
            $driver = $driver->getPrevious();
        }

        return in_array((string) $driver->getCode(), ['40001', '40P01'], true)
            || str_contains($driver->getMessage(), 'Record has changed since last read in table');
    }
}
