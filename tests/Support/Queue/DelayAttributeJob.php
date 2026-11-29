<?php

// Test job: asks for a 901 s delay with Laravel 13's #[Delay] attribute, one second more than SQS can hold.

namespace Moonrise\Runtime\Tests\Support\Queue;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\Attributes\Delay;

#[Delay(901)]
final class DelayAttributeJob implements ShouldQueue
{
    use Dispatchable, Queueable;

    public function handle(): void {}
}
