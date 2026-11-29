<?php

// A queued job for worker tests that writes one ledger file per attempt as it starts and as it ends, with the pid
// that ran it, so a test can see which process ran which attempt and whether it finished. Behaviours:
//   succeed         work for $seconds, then return
//   throw           work, then throw
//   release         work, then release itself back onto the queue
//   fail-then-work  call $this->fail() first, then keep working for $seconds (the handler is not stopped by it)

namespace Moonrise\Runtime\Tests\Support\WorkerApp;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use RuntimeException;

final class LedgerJob implements ShouldQueue
{
    use InteractsWithQueue, Queueable;

    public int $tries = 1;

    public function __construct(
        public string $ledger,
        public string $id,
        public float $seconds,
        public string $behaviour = 'succeed',
    ) {}

    public function handle(): void
    {
        $attempt = $this->attempts();
        $this->write("started.{$attempt}");

        if ($this->behaviour === 'fail-then-work') {
            $this->fail(new RuntimeException('failed on purpose, and still working'));
        }

        $this->work();
        $this->write("finished.{$attempt}");

        match ($this->behaviour) {
            'throw' => throw new RuntimeException('thrown on purpose'),
            'release' => $this->release(),
            default => null,
        };
    }

    private function work(): void
    {
        $until = microtime(true) + $this->seconds;

        while (microtime(true) < $until) {
            usleep(20_000);
        }
    }

    private function write(string $event): void
    {
        if (! is_dir($this->ledger)) {
            @mkdir($this->ledger, recursive: true);
        }

        file_put_contents("{$this->ledger}/{$this->id}.{$event}", json_encode(['pid' => getmypid(), 'at' => microtime(true)]));
    }
}
