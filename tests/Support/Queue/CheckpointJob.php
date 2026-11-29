<?php

// A queued job for in-process worker tests: it runs a test hook while its handler is still working, after doing
// what its behaviour says first (succeed, throw, release, fail() and keep working, or run sync children: one through
// dispatchSync, a sync chain, or a sync batch).

namespace Moonrise\Runtime\Tests\Support\Queue;

use Closure;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Bus;
use RuntimeException;

final class CheckpointJob implements ShouldQueue
{
    use InteractsWithQueue, Queueable;

    public static ?Closure $whileWorking = null;

    public int $tries = 3;

    public function __construct(public string $behaviour = 'succeed') {}

    public function handle(): void
    {
        if ($this->behaviour === 'fail-then-work') {
            $this->fail(new RuntimeException('failed on purpose, and still working'));
        }

        match ($this->behaviour) {
            'sync-child' => dispatch_sync(new SyncChildJob),
            'sync-chain' => Bus::chain([new SyncChildJob('first'), new SyncChildJob('second')])->onConnection('sync')->dispatch(),
            'sync-batch' => Bus::batch([new SyncChildJob('batched')])->onConnection('sync')->dispatch(),
            default => null,
        };

        (self::$whileWorking)?->__invoke($this->behaviour);

        match ($this->behaviour) {
            'throw' => throw new RuntimeException('thrown on purpose'),
            'release' => $this->release(),
            default => null,
        };
    }
}
