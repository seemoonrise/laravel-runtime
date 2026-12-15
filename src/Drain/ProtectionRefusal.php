<?php

// Why the ECS agent refused a task-protection request, for the refusals Moonrise treats differently from an error.

namespace Moonrise\Runtime\Drain;

enum ProtectionRefusal: string
{
    /**
     * ECS answered failure.Reason DEPLOYMENT_BLOCKED: the service holds more protected tasks than its desired count
     * (AWS), so it is scaling in or replacing tasks and wants no new work started here. Expected, not an error.
     */
    case DeploymentBlocked = 'DEPLOYMENT_BLOCKED';

    /** The refusal a failure.Reason names, or null for any reason Moonrise has no special handling for. */
    public static function fromReason(string $reason): ?self
    {
        return self::tryFrom($reason);
    }
}
