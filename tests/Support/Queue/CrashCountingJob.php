<?php

// Test job: unlimited tries, one exception allowed, crashes counted as exceptions (Laravel 13's
// countCrashesAsExceptions), and doing nothing when it runs.

namespace Moonrise\Runtime\Tests\Support\Queue;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;

final class CrashCountingJob implements ShouldQueue
{
    use Dispatchable, Queueable;

    public $tries = 0;

    public $maxExceptions = 1;

    public $countCrashesAsExceptions = true;

    public function handle(): void {}
}
