<?php

// Test job: a batched job that fails as many times as a test says, then succeeds.

namespace Moonrise\Runtime\Tests\Support\Queue;

use Illuminate\Bus\Batchable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use RuntimeException;

final class FlakyBatchedJob implements ShouldQueue
{
    use Batchable, Dispatchable, InteractsWithQueue, Queueable;

    public static int $failuresLeft = 0;

    public function handle(): void
    {
        if (self::$failuresLeft > 0) {
            self::$failuresLeft--;

            throw new RuntimeException('Not this time.');
        }
    }
}
