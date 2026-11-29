<?php

// Asks ECS not to stop this task (scale-in or deployment) for a while, or lets it go.

namespace Moonrise\Runtime\Drain;

use Carbon\CarbonImmutable;

interface TaskProtection
{
    /**
     * Protect this task for the next $minutes (ECS allows 1 to 2,880). Calling again renews the lease.
     *
     * @return CarbonImmutable when the protection ECS confirmed runs out
     */
    public function protect(int $minutes): CarbonImmutable;

    /** Drop protection so ECS may stop this task. */
    public function release(): void;
}
