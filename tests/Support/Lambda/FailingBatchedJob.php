<?php

// Test job: a batched job that always throws, so its failure is recorded in its batch.

namespace Moonrise\Runtime\Tests\Support\Lambda;

use Illuminate\Bus\Batchable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use RuntimeException;

final class FailingBatchedJob implements ShouldQueue
{
    use Batchable, InteractsWithQueue, Queueable;

    public function handle(): void
    {
        throw new RuntimeException('The batched job failed on purpose.');
    }
}
