<?php

// Test double: a task whose ARN is fixed, or not known (null), like an unreachable metadata endpoint.

namespace Moonrise\Runtime\Tests\Support\Drain;

use Moonrise\Runtime\Drain\TaskIdentity;

final class FixedTaskIdentity implements TaskIdentity
{
    public function __construct(public ?string $arn = 'arn:aws:ecs:us-east-2:123456789012:task/moonrise-a1b2c3/0123456789abcdef') {}

    public function taskArn(): ?string
    {
        return $this->arn;
    }
}
