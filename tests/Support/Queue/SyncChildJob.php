<?php

// A queued job an outer job runs synchronously (dispatchSync, a sync chain, a sync batch). It goes through SyncQueue,
// which fires its own JobProcessing and JobAttempted while the outer attempt is still running.

namespace Moonrise\Runtime\Tests\Support\Queue;

use Closure;
use Illuminate\Bus\Batchable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

final class SyncChildJob implements ShouldQueue
{
    use Batchable, Dispatchable, InteractsWithQueue, Queueable;

    public static ?Closure $whileWorking = null;

    public function __construct(public string $name = 'child') {}

    public function handle(): void
    {
        (self::$whileWorking)?->__invoke($this->name);
    }
}
