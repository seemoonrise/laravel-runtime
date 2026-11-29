<?php

// Test double: Horizon that is running until a test says otherwise, and counts stop requests.

namespace Moonrise\Runtime\Tests\Support\Drain;

use Moonrise\Runtime\Drain\WorkerControl;

final class FakeWorkerControl implements WorkerControl
{
    public int $stopRequests = 0;

    public bool $running = true;

    /** @var (\Closure(): void)|null run as the workers are looked at: something happening meanwhile */
    public ?\Closure $whileLooking = null;

    public function stop(): void
    {
        $this->stopRequests++;
    }

    public function isRunning(): bool
    {
        if ($this->whileLooking !== null) {
            ($this->whileLooking)();
        }

        return $this->running;
    }
}
