<?php

// Thrown at boot when a named binding (M6-D1) is missing a part or names an engine Moonrise does not run. The process
// stops rather than fill the gap from the default connection's settings, which would point the binding at the wrong
// database. The compiler writes every part of a binding together.

namespace Moonrise\Runtime\Resources\Exceptions;

use RuntimeException;

final class UnusableResourceBinding extends RuntimeException
{
    /** @param list<string> $variables */
    public static function missing(array $variables): self
    {
        return new self('Moonrise: the named binding is missing '.implode(', ', $variables).'. The compiler writes every part of a binding together, so this release\'s environment is incomplete.');
    }

    public static function unknownDriver(string $variable, string $driver): self
    {
        return new self("Moonrise: {$variable} is [{$driver}]; a managed database is mysql or pgsql.");
    }
}
