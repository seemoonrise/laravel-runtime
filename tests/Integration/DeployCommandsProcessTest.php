<?php

// `moonrise:deploy-commands` as a real process (WorkerApp): StopTask at the deadline sends SIGTERM, which must reach the
// running command; nothing after it runs, and the task exits 128 + 15 with a "stopped" summary line.

namespace Moonrise\Runtime\Tests\Integration;

use Moonrise\Runtime\Tests\Support\WorkerApp\WorkerApp;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[RequiresPhpExtension('pcntl')]
#[RequiresPhpExtension('posix')]
final class DeployCommandsProcessTest extends TestCase
{
    private WorkerApp $app;

    protected function setUp(): void
    {
        $this->app = WorkerApp::create();
    }

    protected function tearDown(): void
    {
        $this->app->destroy();
    }

    #[Test]
    public function a_stop_at_the_deadline_reaches_the_running_command_and_nothing_after_it_runs(): void
    {
        $long = 'pcntl_async_signals(true); pcntl_signal(SIGTERM, function () { touch($GLOBALS["argv"][2]); exit(143); }); touch($argv[1]); sleep(30);';
        $commands = [
            [PHP_BINARY, '-r', $long, $this->app->path('started'), $this->app->path('got-term')],
            [PHP_BINARY, '-r', 'touch($argv[1]);', $this->app->path('second-ran')],
        ];
        $task = $this->app->startArtisan(['moonrise:deploy-commands'], ['MOONRISE_DEPLOY_COMMANDS' => json_encode($commands)]);
        $this->assertTrue($this->app->waitFor(fn () => is_file($this->app->path('started'))), $task->stderr());

        $task->signal(SIGTERM);

        $this->assertSame(143, $task->wait(20));
        $this->assertFileExists($this->app->path('got-term'), 'SIGTERM did not reach the running command.');
        $this->assertFileDoesNotExist($this->app->path('second-ran'));
        $this->assertStringContainsString('"moonrise":"deploy-commands","outcome":"stopped","exit":143,"ran":1,"count":2', $task->stderr());
    }
}
