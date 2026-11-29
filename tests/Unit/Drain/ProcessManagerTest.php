<?php

// Unit tests for ProcessManager: which queue worker a worker task runs (MOONRISE_PROCESS_MANAGER), and its command.

namespace Moonrise\Runtime\Tests\Unit\Drain;

use InvalidArgumentException;
use Moonrise\Runtime\Drain\ProcessManager;
use Moonrise\Runtime\Process\MemoryLimit;
use Moonrise\Runtime\Queue\QueueWorkOptions;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class ProcessManagerTest extends TestCase
{
    #[Test]
    #[TestWith([null])]
    #[TestWith([''])]
    #[TestWith(['horizon'])]
    public function horizon_is_the_default(?string $setting): void
    {
        $this->assertSame(ProcessManager::Horizon, ProcessManager::fromSetting($setting));
    }

    #[Test]
    public function queue_work_is_chosen_by_name(): void
    {
        $this->assertSame(ProcessManager::QueueWork, ProcessManager::fromSetting('queue-work'));
    }

    #[Test]
    public function an_unknown_process_manager_names_the_variable(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('MOONRISE_PROCESS_MANAGER');

        ProcessManager::fromSetting('supervisord');
    }

    #[Test]
    public function horizon_runs_the_apps_own_horizon_configuration(): void
    {
        $this->assertSame(['/usr/bin/php', '/app/artisan', 'horizon'], ProcessManager::Horizon->commandLine('/usr/bin/php', '/app/artisan', null));
    }

    #[Test]
    public function queue_work_runs_queue_work_with_the_tasks_options(): void
    {
        $options = QueueWorkOptions::fromSettings('database:leads', '240', '{"tries":5}');

        $this->assertSame(
            ['/usr/bin/php', '/app/artisan', 'queue:work', 'database', '--name=moonrise', '--queue=leads', '--timeout=240', '--tries=5'],
            ProcessManager::QueueWork->commandLine('/usr/bin/php', '/app/artisan', $options, '-1'),
        );
    }

    #[Test]
    public function queue_work_raises_a_php_memory_limit_that_is_below_its_restart_threshold(): void
    {
        $options = QueueWorkOptions::fromSettings('database:leads', '240', '{"memory":768}');

        $this->assertSame(
            ['/usr/bin/php', '-d', 'memory_limit=864M', '/app/artisan', 'queue:work', 'database', '--name=moonrise', '--queue=leads', '--timeout=240', '--memory=768'],
            ProcessManager::QueueWork->commandLine('/usr/bin/php', '/app/artisan', $options, '128M'),
        );
    }

    #[Test]
    public function queue_work_without_a_memory_option_uses_its_own_default_of_128(): void
    {
        $options = QueueWorkOptions::fromSettings('database:leads', null, null);

        $this->assertSame(
            ['/usr/bin/php', '-d', 'memory_limit=160M', '/app/artisan', 'queue:work', 'database', '--name=moonrise', '--queue=leads'],
            ProcessManager::QueueWork->commandLine('/usr/bin/php', '/app/artisan', $options, '128M'),
        );
    }

    #[Test]
    #[TestWith(['-1'])]
    #[TestWith(['1G'])]
    #[TestWith(['864M'])]
    public function queue_work_never_lowers_a_limit_the_image_chose(string $current): void
    {
        $options = QueueWorkOptions::fromSettings('database:leads', null, '{"memory":768}');

        $this->assertSame(
            ['/usr/bin/php', '/app/artisan', 'queue:work', 'database', '--name=moonrise', '--queue=leads', '--memory=768'],
            ProcessManager::QueueWork->commandLine('/usr/bin/php', '/app/artisan', $options, $current),
        );
    }

    #[Test]
    public function queue_work_reads_the_running_php_limit_when_none_is_given(): void
    {
        $options = QueueWorkOptions::fromSettings('database:leads', null, '{"memory":768}');
        $command = ProcessManager::QueueWork->commandLine('/usr/bin/php', '/app/artisan', $options);

        $this->assertSame(MemoryLimit::flags(768, (string) ini_get('memory_limit')), array_slice($command, 1, count($command) - 7));
    }

    #[Test]
    public function horizon_is_left_alone_whatever_the_php_limit_is(): void
    {
        $this->assertSame(['/usr/bin/php', '/app/artisan', 'horizon'], ProcessManager::Horizon->commandLine('/usr/bin/php', '/app/artisan', null, '128M'));
    }
}
