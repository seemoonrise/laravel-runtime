<?php

// Test double: records every protect() lease length and every release(), and can fail like the ECS agent (a few
// throttled calls, every call while a deployment blocks protection, or every call refused for a named reason). Each call can run a hook first, so a test can
// see what the gate said at that moment.

namespace Moonrise\Runtime\Tests\Support\Drain;

use Carbon\CarbonImmutable;
use Closure;
use Moonrise\Runtime\Drain\Exceptions\TaskProtectionFailed;
use Moonrise\Runtime\Drain\TaskProtection;

final class FakeTaskProtection implements TaskProtection
{
    /** @var list<int> */
    public array $protectedFor = [];

    /** @var list<float> microtime of each confirmed protect() */
    public array $protectedAtMicrotime = [];

    public int $releases = 0;

    public int $failuresToThrow = 0;

    public int $releaseFailuresToThrow = 0;

    public bool $deploymentBlocked = false;

    /** @var string|null every protect() is refused with this failure.Reason */
    public ?string $refusedWith = null;

    /** @var string|null every release() is refused with this failure.Reason */
    public ?string $releaseRefusedWith = null;

    /** @var Closure(string): void|null called with "protect" or "release" before the call takes effect */
    public ?Closure $before = null;

    /** Every protect() call, refused or not. */
    public int $protectAttempts = 0;

    public function protect(int $minutes): CarbonImmutable
    {
        $this->protectAttempts++;
        $this->before?->__invoke('protect');

        if ($this->deploymentBlocked) {
            throw TaskProtectionFailed::refusedBy('DEPLOYMENT_BLOCKED');
        }

        if ($this->refusedWith !== null) {
            throw TaskProtectionFailed::refusedBy($this->refusedWith);
        }

        if ($this->failuresToThrow > 0) {
            $this->failuresToThrow--;

            throw TaskProtectionFailed::because('ThrottlingException: Rate exceeded');
        }

        $this->protectedFor[] = $minutes;
        $this->protectedAtMicrotime[] = microtime(true);

        return CarbonImmutable::now()->addMinutes($minutes);
    }

    public function release(): void
    {
        $this->before?->__invoke('release');

        if ($this->releaseRefusedWith !== null) {
            throw TaskProtectionFailed::refusedBy($this->releaseRefusedWith);
        }

        if ($this->releaseFailuresToThrow > 0) {
            $this->releaseFailuresToThrow--;

            throw TaskProtectionFailed::because('ThrottlingException: Rate exceeded');
        }

        $this->releases++;
    }
}
