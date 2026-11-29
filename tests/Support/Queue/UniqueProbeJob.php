<?php

// Test job: unique by a fixed id, so dispatching it twice while the first is queued pushes it once.

namespace Moonrise\Runtime\Tests\Support\Queue;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;

final class UniqueProbeJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, Queueable;

    public function uniqueId(): string
    {
        return 'the-same-job';
    }

    public function handle(): void {}
}
