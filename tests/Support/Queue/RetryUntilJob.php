<?php

// Test job: retried until a fixed time (MOONRISE_TEST_RETRY_UNTIL, a Unix time the test sets), doing nothing when it runs.

namespace Moonrise\Runtime\Tests\Support\Queue;

use DateTimeInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Carbon;

final class RetryUntilJob implements ShouldQueue
{
    use Dispatchable, Queueable;

    public function __construct(public int $until) {}

    public function retryUntil(): DateTimeInterface
    {
        return Carbon::createFromTimestamp($this->until);
    }

    public function handle(): void {}
}
