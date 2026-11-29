<?php

// Thrown when MOONRISE_QUEUE_ROUTES or MOONRISE_QUEUE_INVENTORY cannot be read (not JSON, or not the shape the compiler writes). The process stops rather than guess where jobs go, as moonrise-env stops on a config bundle it cannot read.

namespace Moonrise\Runtime\Queue\Exceptions;

use RuntimeException;

final class UnknownQueueRoutes extends RuntimeException
{
    public static function unreadable(string $variable, string $why): self
    {
        return new self("Moonrise: {$variable} cannot be read ({$why}), so no job can be placed. The compiler writes it; nothing was dispatched.");
    }
}
