<?php

// Test double: reports a fixed live release, or fails like an unreachable parameter store, or with any error.

namespace Moonrise\Runtime\Tests\Support\Drain;

use Moonrise\Runtime\Drain\Exceptions\LiveReleaseUnknown;
use Moonrise\Runtime\Drain\ReleaseSource;

final class FakeReleaseSource implements ReleaseSource
{
    public bool $unavailable = false;

    public ?\Throwable $explodes = null;

    public int $reads = 0;

    public function __construct(public int $live) {}

    public function liveRelease(): int
    {
        $this->reads++;

        if ($this->explodes !== null) {
            throw $this->explodes;
        }

        if ($this->unavailable) {
            throw new LiveReleaseUnknown('parameter store unreachable');
        }

        return $this->live;
    }
}
