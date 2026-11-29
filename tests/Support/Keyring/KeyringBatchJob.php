<?php

// Test job: a do-nothing batch member that records its success in its batch (Laravel records a batch job's outcome
// only for jobs that use both Batchable and InteractsWithQueue), so the batch's callbacks run.

namespace Moonrise\Runtime\Tests\Support\Keyring;

use Illuminate\Bus\Batchable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

final class KeyringBatchJob implements ShouldQueue
{
    use Batchable, Dispatchable, InteractsWithQueue, Queueable;

    public function handle(): void {}
}
