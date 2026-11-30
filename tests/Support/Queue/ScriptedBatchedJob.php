<?php

// Test job: a named batched job that fails as many times as a test scripts for its name, then succeeds, noting the class of the Batch it was handed each time it ran.

namespace Moonrise\Runtime\Tests\Support\Queue;

use Illuminate\Bus\Batchable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use RuntimeException;

final class ScriptedBatchedJob implements ShouldQueue
{
    use Batchable, InteractsWithQueue, Queueable;

    /** @var array<string, int> job name => failures still to come */
    public static array $failuresLeft = [];

    /** @var list<class-string> the class of $this->batch() at each run */
    public static array $batchClassesSeen = [];

    public function __construct(public string $name) {}

    public function handle(): void
    {
        $batch = $this->batch();
        self::$batchClassesSeen[] = $batch === null ? 'none' : $batch::class;

        if ((self::$failuresLeft[$this->name] ?? 0) > 0) {
            self::$failuresLeft[$this->name]--;

            throw new RuntimeException("{$this->name} failed on purpose.");
        }
    }
}
