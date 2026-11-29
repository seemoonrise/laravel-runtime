<?php

// Feature tests for how the provider puts the protection gate on a worker: only under bin/moonrise-worker
// (MOONRISE_WORKER_ENTRYPOINT=1) and only in a queue:work or horizon:work process, under the --name it runs as.
// A callback an app already registered for that name is left alone, so WorkerStarting can refuse to start.

namespace Moonrise\Runtime\Tests\Feature\Queue;

use Illuminate\Queue\Events\WorkerStarting;
use Illuminate\Queue\Worker;
use Illuminate\Queue\WorkerOptions;
use Moonrise\Runtime\Queue\ActivityListener;
use Moonrise\Runtime\Queue\Exceptions\PopCallbackNotMoonrises;
use Moonrise\Runtime\Queue\ProtectedPop;
use Moonrise\Runtime\Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;

final class GateRegistrationTest extends TestCase
{
    /** @var list<string> */
    private array $savedArgv;

    protected function setUp(): void
    {
        $this->savedArgv = $_SERVER['argv'] ?? [];

        parent::setUp();
    }

    protected function tearDown(): void
    {
        $_SERVER['argv'] = $this->savedArgv;
        putenv('MOONRISE_WORKER_ENTRYPOINT');

        foreach (['moonrise', 'thumbnails-pool', 'default'] as $name) {
            Worker::popUsing($name, null);
        }

        parent::tearDown();
    }

    #[Test]
    public function a_queue_work_process_under_the_entrypoint_pops_through_the_gate(): void
    {
        $this->boot(['artisan', 'queue:work', 'database', '--name=moonrise'], underEntrypoint: true);

        $this->assertInstanceOf(ProtectedPop::class, ActivityListener::registeredFor('moonrise'));
        event(new WorkerStarting('database', 'default', new WorkerOptions(name: 'moonrise')));
    }

    #[Test]
    public function a_horizon_worker_gets_the_gate_under_its_supervisors_workers_name(): void
    {
        $this->boot(['artisan', 'horizon:work', 'redis', '--name=thumbnails-pool', '--supervisor=host:thumbnails'], underEntrypoint: true);

        $this->assertInstanceOf(ProtectedPop::class, ActivityListener::registeredFor('thumbnails-pool'));
        $this->assertNull(ActivityListener::registeredFor('default'));
    }

    #[Test]
    public function an_apps_own_callback_is_left_in_place_and_the_worker_refuses_to_start(): void
    {
        $apps = fn ($pop, $queue) => $pop($queue);
        Worker::popUsing('moonrise', $apps);

        $this->boot(['artisan', 'queue:work', 'database', '--name=moonrise'], underEntrypoint: true);

        $this->assertSame($apps, ActivityListener::registeredFor('moonrise'));
        $this->expectException(PopCallbackNotMoonrises::class);
        event(new WorkerStarting('database', 'default', new WorkerOptions(name: 'moonrise')));
    }

    #[Test]
    public function an_apps_callback_registered_after_boot_also_stops_the_worker(): void
    {
        $this->boot(['artisan', 'queue:work', 'database', '--name=moonrise'], underEntrypoint: true);
        Worker::popUsing('moonrise', fn ($pop, $queue) => $pop($queue));

        $this->expectException(PopCallbackNotMoonrises::class);
        event(new WorkerStarting('database', 'default', new WorkerOptions(name: 'moonrise')));
    }

    #[Test]
    public function horizons_master_and_other_commands_get_no_callback(): void
    {
        $this->boot(['artisan', 'horizon'], underEntrypoint: true);

        $this->assertNull(ActivityListener::registeredFor('default'));
    }

    #[Test]
    public function outside_the_entrypoint_workers_pop_as_laravel_does(): void
    {
        $this->boot(['artisan', 'queue:work', 'database', '--name=moonrise'], underEntrypoint: false);

        $this->assertNull(ActivityListener::registeredFor('moonrise'));
        event(new WorkerStarting('database', 'default', new WorkerOptions(name: 'moonrise')));
    }

    /** @param list<string> $argv */
    private function boot(array $argv, bool $underEntrypoint): void
    {
        $_SERVER['argv'] = $argv;
        putenv($underEntrypoint ? 'MOONRISE_WORKER_ENTRYPOINT=1' : 'MOONRISE_WORKER_ENTRYPOINT');
        $this->refreshApplication();
    }
}
