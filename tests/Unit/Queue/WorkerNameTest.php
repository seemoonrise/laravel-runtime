<?php

// Unit tests for WorkerName: the name this process's queue worker runs as, read from its command line the way
// Laravel's queue:work (and Horizon's horizon:work, which extends it) reads --name, default "default". Only those
// two commands run a Worker; anything else has no worker name.

namespace Moonrise\Runtime\Tests\Unit\Queue;

use Moonrise\Runtime\Queue\WorkerName;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class WorkerNameTest extends TestCase
{
    #[Test]
    #[TestWith([['artisan', 'queue:work', 'database', '--name=moonrise', '--queue=leads'], 'moonrise'])]
    #[TestWith([['artisan', 'horizon:work', 'redis', '--name=thumbnails-pool', '--supervisor=host:thumbnails'], 'thumbnails-pool'])]
    #[TestWith([['artisan', 'horizon:work', 'redis', '--name', 'spaced-pool', '--supervisor=x'], 'spaced-pool'])]
    #[TestWith([['artisan', 'queue:work'], 'default'])]
    #[TestWith([['artisan', '--env=production', 'queue:work', 'redis'], 'default'])]
    #[TestWith([['/app/artisan', 'queue:work', '--name='], ''])]
    public function a_worker_command_runs_under_its_name(array $argv, string $name): void
    {
        $this->assertSame($name, WorkerName::fromArgv($argv));
    }

    #[Test]
    #[TestWith([['artisan', 'horizon']])]
    #[TestWith([['artisan', 'horizon:supervisor', 'host:default', 'redis']])]
    #[TestWith([['artisan', 'moonrise:drain']])]
    #[TestWith([['artisan', 'queue:work-later']])]
    #[TestWith([['artisan']])]
    #[TestWith([[]])]
    public function anything_else_is_not_a_worker(array $argv): void
    {
        $this->assertNull(WorkerName::fromArgv($argv));
    }
}
