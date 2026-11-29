<?php

// Test job: allowed two tries, and doing nothing when it runs.

namespace Moonrise\Runtime\Tests\Support\Queue;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;

final class TwoTriesJob implements ShouldQueue
{
    use Dispatchable, Queueable;

    public $tries = 2;

    public function handle(): void {}
}
