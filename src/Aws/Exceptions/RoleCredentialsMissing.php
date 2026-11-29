<?php

// Thrown when the variables that carry the task or function role's credentials are missing, naming the one to set.

namespace Moonrise\Runtime\Aws\Exceptions;

use RuntimeException;

final class RoleCredentialsMissing extends RuntimeException
{
    public static function variable(string $name, string $where): self
    {
        return new self("Moonrise: {$name} is not set, so {$where}'s role credentials cannot be used.");
    }
}
