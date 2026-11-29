<?php

// Test job: names its queue with Laravel 13's #[Queue] attribute instead of onQueue() (Laravel 12 ignores the attribute).

namespace Moonrise\Runtime\Tests\Support\Queue;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\Attributes\Queue;

#[Queue('reports')]
final class QueueAttributeJob implements ShouldQueue
{
    use Dispatchable, Queueable;

    public function handle(): void {}
}
