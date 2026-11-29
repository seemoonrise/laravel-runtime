<?php

// Run as a separate process: one tick of the real DrainCoordinator on <state dir>, as the drain loop would run it with
// no idle grace left, against a fake ECS. Prints {"dropped": bool, "state": "..."}: whether it took protection away.

require dirname(__DIR__, 3).'/vendor/autoload.php';

use Carbon\CarbonImmutable;
use Moonrise\Runtime\Drain\DrainCoordinator;
use Moonrise\Runtime\Drain\ProtectionGate;
use Moonrise\Runtime\Tests\Support\Drain\FakeReleaseSource;
use Moonrise\Runtime\Tests\Support\Drain\FakeTaskProtection;
use Moonrise\Runtime\Tests\Support\Drain\FakeWorkerControl;

$protection = new FakeTaskProtection;
$coordinator = new DrainCoordinator(
    myRelease: 42,
    releases: new FakeReleaseSource(42),
    protection: $protection,
    workers: new FakeWorkerControl,
    gate: new ProtectionGate($argv[1]),
    idleGraceSeconds: 0,
);

$state = $coordinator->tick(CarbonImmutable::now());

echo json_encode(['dropped' => $protection->releases === 1, 'state' => $state->value]);
