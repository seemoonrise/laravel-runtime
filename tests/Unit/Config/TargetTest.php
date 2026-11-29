<?php

// Unit tests for Target: where moonrise-env runs, from the variables ECS and Lambda set.

namespace Moonrise\Runtime\Tests\Unit\Config;

use Moonrise\Runtime\Config\Exceptions\ConfigLoadFailed;
use Moonrise\Runtime\Config\Target;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class TargetTest extends TestCase
{
    #[Test]
    public function ecs_containers_are_recognised_by_their_metadata_endpoint(): void
    {
        $this->assertSame(Target::Container, Target::detect(['ECS_CONTAINER_METADATA_URI_V4' => 'http://169.254.170.2/v4/abc']));
    }

    #[Test]
    public function lambda_is_recognised_by_its_function_name(): void
    {
        $this->assertSame(Target::Lambda, Target::detect(['AWS_LAMBDA_FUNCTION_NAME' => 'moonrise-a1b2c3-web']));
    }

    #[Test]
    public function neither_fails_closed(): void
    {
        $this->expectException(ConfigLoadFailed::class);
        $this->expectExceptionMessage('ECS_CONTAINER_METADATA_URI_V4');

        Target::detect(['PATH' => '/usr/bin']);
    }

    #[Test]
    public function both_fail_closed(): void
    {
        $this->expectException(ConfigLoadFailed::class);

        Target::detect(['ECS_CONTAINER_METADATA_URI_V4' => 'http://x', 'AWS_LAMBDA_FUNCTION_NAME' => 'y']);
    }
}
