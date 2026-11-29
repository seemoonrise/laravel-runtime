<?php

// Test double: a queue factory whose connections answer size() from a fixed map ("connection:queue" => size); a size of null throws, as a backend that cannot be reached would.

namespace Moonrise\Runtime\Tests\Support\Queue;

use Illuminate\Contracts\Queue\Factory;
use Illuminate\Contracts\Queue\Queue;
use Illuminate\Queue\NullQueue;
use RuntimeException;

final class FixedDepthQueues implements Factory
{
    /** @var list<string> every size() asked, as "connection:queue" */
    public array $asked = [];

    /** @param array<string, int|null> $sizes */
    public function __construct(private readonly array $sizes) {}

    public function connection($name = null): Queue
    {
        $factory = $this;

        return new class($factory, (string) $name) extends NullQueue
        {
            public function __construct(private readonly FixedDepthQueues $factory, private readonly string $name) {}

            public function size($queue = null): int
            {
                return $this->factory->sizeOf($this->name, (string) $queue);
            }
        };
    }

    public function sizeOf(string $connection, string $queue): int
    {
        $this->asked[] = "{$connection}:{$queue}";
        $size = $this->sizes["{$connection}:{$queue}"] ?? null;

        return $size ?? throw new RuntimeException('The backend could not be reached.');
    }
}
