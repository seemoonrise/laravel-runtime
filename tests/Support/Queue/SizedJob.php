<?php

// Test job: carries a blob of a chosen size, so a test can put its payload exactly at, or just past, SQS's limit.

namespace Moonrise\Runtime\Tests\Support\Queue;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;

final class SizedJob implements ShouldQueue
{
    use Dispatchable, Queueable;

    public string $blob;

    public function __construct(int $bytes)
    {
        $this->blob = str_repeat('a', $bytes);
    }

    public function handle(): void {}
}
