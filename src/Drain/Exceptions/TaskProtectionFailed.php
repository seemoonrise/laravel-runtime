<?php

// Thrown when the ECS agent did not confirm a task-protection change. The coordinator retries on its next tick.
// `refusal` is set only when the agent answered with a failure.Reason Moonrise knows (ProtectionRefusal).

namespace Moonrise\Runtime\Drain\Exceptions;

use Moonrise\Runtime\Drain\ProtectionRefusal;
use RuntimeException;
use Throwable;

final class TaskProtectionFailed extends RuntimeException
{
    public function __construct(string $message, ?Throwable $previous = null, public readonly ?ProtectionRefusal $refusal = null)
    {
        parent::__construct($message, 0, $previous);
    }

    public static function because(string $reason, ?Throwable $previous = null): self
    {
        return new self("Moonrise: ECS task protection failed: {$reason}", $previous);
    }

    /** The agent's own failure.Reason: the one place it is read into a ProtectionRefusal. */
    public static function refusedBy(string $reason): self
    {
        return new self("Moonrise: ECS task protection failed: {$reason}", refusal: ProtectionRefusal::fromReason($reason));
    }

    /** ECS is scaling this service in (or replacing its tasks) and refuses protection for new work: expected, not an error. */
    public function isScaleInRefusal(): bool
    {
        return $this->refusal === ProtectionRefusal::DeploymentBlocked;
    }
}
