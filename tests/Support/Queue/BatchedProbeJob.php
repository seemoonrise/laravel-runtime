<?php

// Test job: a do-nothing job that can belong to a batch.

namespace Moonrise\Runtime\Tests\Support\Queue;

use Illuminate\Bus\Batchable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;

final class BatchedProbeJob implements ShouldQueue
{
    use Batchable, Dispatchable, Queueable;

    public function handle(): void {}
}
