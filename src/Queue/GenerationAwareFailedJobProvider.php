<?php

// The failed-job store for both targets when the app keeps failures in database-uuids (M5-D6): one row per job uuid, written by an atomic upsert so every failure writer (Lambda's FailureRecorder, and queue:work and Horizon through queue.failer) agrees. A payload carries "moonriseFailureGeneration" (a ULID, so later sorts higher) once Moonrise retried it; none sorts lowest:
//   - no row yet: the failure is inserted;
//   - a row of the same or a newer generation: this failure is already recorded or superseded (a duplicate or a late delivery), so nothing changes;
//   - a row of an older generation: the retried job failed again, so its payload, exception, place and time replace the row's, keeping the uuid that batches count by.
// A unique-key race between two writers is settled by reading the row again. A payload without a uuid is left to Laravel's own provider: it has no key to deduplicate by.
// Retries (M5-D6, FailedJobRetry and Moonrise's queue:retry): the pushed payload keeps its uuid and gets a newer generation (withNewGeneration), and after the push the row is forgotten only while it still holds the generation that was retried (forgetIfGeneration), under its row lock, so a retry that already failed again keeps its own failure. While Moonrise's queue:retry runs (whileRetrying), forget() of a job it stamped is that conditional forget.

namespace Moonrise\Runtime\Queue;

use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Queue\Failed\DatabaseUuidFailedJobProvider;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;
use Throwable;

class GenerationAwareFailedJobProvider extends DatabaseUuidFailedJobProvider
{
    public const string GENERATION = 'moonriseFailureGeneration';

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

        try {
            return $this->upsert((string) $connection, (string) $queue, (string) $payload, $exception);
        } catch (UniqueConstraintViolationException) {
            return $this->upsert((string) $connection, (string) $queue, (string) $payload, $exception);
        }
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
        return $this->getTable()->getConnection()->transaction(function () use ($uuid, $generation): bool {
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

        return $this->getTable()->getConnection()->transaction(function () use ($uuid, $payload, $values): string {
            $row = $this->getTable()->where('uuid', $uuid)->lockForUpdate()->first(['payload']);

            if ($row === null) {
                $this->getTable()->insert(['uuid' => $uuid, ...$values]);
            } elseif (self::isNewer(self::generationOf($payload), self::generationOf((string) $row->payload))) {
                $this->getTable()->where('uuid', $uuid)->update($values);
            }

            return $uuid;
        });
    }
}
