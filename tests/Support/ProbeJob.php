<?php

// A do-nothing queued job used by the routing tests.

namespace Moonrise\Runtime\Tests\Support;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;

final class ProbeJob implements ShouldQueue
{
    use Dispatchable, Queueable;

    public function handle(): void {}
}
