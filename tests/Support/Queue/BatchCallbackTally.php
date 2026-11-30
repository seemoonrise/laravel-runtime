<?php

// Test helper: counts every batch callback Laravel fires (progress, failure, catch, then and finally, as static callables a batch's options can store) and every cancel. A cancel is counted from the repository's own write (the update that sets job_batches.cancelled_at, the same statement in Laravel 12 and 13), since Laravel 12 fires no BatchCanceled event and a cancelled_at value can repeat within one second.

namespace Moonrise\Runtime\Tests\Support\Queue;

use Illuminate\Bus\Batch;
use Illuminate\Bus\PendingBatch;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Throwable;

final class BatchCallbackTally
{
    /** @var array{cancel: int, progress: int, failure: int, catch: int, then: int, finally: int} */
    public static array $counts = ['cancel' => 0, 'progress' => 0, 'failure' => 0, 'catch' => 0, 'then' => 0, 'finally' => 0];

    /** Zeroes the counts and counts each cancel the batch repository writes. */
    public static function start(): void
    {
        self::$counts = ['cancel' => 0, 'progress' => 0, 'failure' => 0, 'catch' => 0, 'then' => 0, 'finally' => 0];
        DB::listen(static function (QueryExecuted $query): void {
            if (preg_match('/^update "job_batches" set "cancelled_at" = /', $query->sql) === 1) {
                self::$counts['cancel']++;
            }
        });
    }

    /** The pending batch with every counting callback registered; failure callbacks only when failures are allowed. */
    public static function on(PendingBatch $pending, bool $allowFailures): PendingBatch
    {
        $pending->progress([self::class, 'countProgress'])
            ->catch([self::class, 'countCatch'])
            ->then([self::class, 'countThen'])
            ->finally([self::class, 'countFinally']);

        return $allowFailures ? $pending->allowFailures([[self::class, 'countFailure']]) : $pending;
    }

    public static function countProgress(Batch $batch, ?Throwable $e = null): void
    {
        self::$counts['progress']++;
    }

    public static function countFailure(Batch $batch, ?Throwable $e = null): void
    {
        self::$counts['failure']++;
    }

    public static function countCatch(Batch $batch, ?Throwable $e = null): void
    {
        self::$counts['catch']++;
    }

    public static function countThen(Batch $batch): void
    {
        self::$counts['then']++;
    }

    public static function countFinally(Batch $batch): void
    {
        self::$counts['finally']++;
    }

    /**
     * Counts written as [cancel, progress, failure, catch, then, finally].
     *
     * @param  array{int, int, int, int, int, int}  $counts
     * @return array{cancel: int, progress: int, failure: int, catch: int, then: int, finally: int}
     */
    public static function of(array $counts): array
    {
        return array_combine(['cancel', 'progress', 'failure', 'catch', 'then', 'finally'], $counts);
    }
}
