<?php

// Unit tests for PlacementMap: which real connection, and which physical queue on it, each named queue is sent to.

namespace Moonrise\Runtime\Tests\Unit\Queue;

use InvalidArgumentException;
use Moonrise\Runtime\Queue\Exceptions\UnroutableQueue;
use Moonrise\Runtime\Queue\Placement;
use Moonrise\Runtime\Queue\PlacementMap;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class PlacementMapTest extends TestCase
{
    #[Test]
    public function a_queue_mapped_to_a_connection_keeps_its_name(): void
    {
        $map = PlacementMap::fromConfig(['routes' => ['speed-tests' => 'sqs'], 'fallback' => 'redis'], 'moonrise');

        $this->assertEquals(new Placement('sqs', 'speed-tests'), $map->placementFor('speed-tests'));
    }

    #[Test]
    public function a_queue_can_be_mapped_to_a_physical_queue_with_another_name(): void
    {
        $map = PlacementMap::fromConfig([
            'routes' => ['lambda-jobs' => ['connection' => 'sqs', 'queue' => 'moonrise-m0-lambda-jobs']],
        ], 'moonrise');

        $this->assertEquals(new Placement('sqs', 'moonrise-m0-lambda-jobs'), $map->placementFor('lambda-jobs'));
    }

    #[Test]
    public function an_array_route_without_a_physical_name_keeps_the_queue_name(): void
    {
        $map = PlacementMap::fromConfig(['routes' => ['lambda-jobs' => ['connection' => 'sqs']]], 'moonrise');

        $this->assertEquals(new Placement('sqs', 'lambda-jobs'), $map->placementFor('lambda-jobs'));
    }

    #[Test]
    public function an_unmapped_queue_goes_to_the_fallback_under_its_own_name(): void
    {
        $map = PlacementMap::fromConfig(['routes' => ['speed-tests' => 'sqs'], 'fallback' => 'redis'], 'moonrise');

        $this->assertEquals(new Placement('redis', 'thumbnails'), $map->placementFor('thumbnails'));
    }

    #[Test]
    public function an_unmapped_queue_is_refused_when_there_is_no_fallback(): void
    {
        $map = PlacementMap::fromConfig(['routes' => ['speed-tests' => 'sqs']], 'moonrise');

        $this->expectException(UnroutableQueue::class);
        $this->expectExceptionMessage('thumbnails');

        $map->placementFor('thumbnails');
    }

    #[Test]
    #[TestWith([['routes' => ['speed-tests' => 'moonrise']]])]
    #[TestWith([['routes' => ['speed-tests' => ['connection' => 'moonrise']]]])]
    #[TestWith([['routes' => [], 'fallback' => 'moonrise']])]
    public function a_route_back_to_the_router_is_rejected(array $config): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('loop');

        PlacementMap::fromConfig($config, 'moonrise');
    }

    #[Test]
    #[TestWith([['speed-tests' => '']])]
    #[TestWith([['speed-tests' => ['queue' => 'moonrise-m0-speed-tests']]])]
    public function a_route_without_a_connection_is_rejected(array $routes): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('speed-tests');

        PlacementMap::fromConfig(['routes' => $routes], 'moonrise');
    }

    #[Test]
    public function a_blank_physical_queue_name_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('physical queue');

        PlacementMap::fromConfig(['routes' => ['speed-tests' => ['connection' => 'sqs', 'queue' => ' ']]], 'moonrise');
    }
}
