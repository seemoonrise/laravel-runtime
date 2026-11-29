<?php

// `php artisan moonrise:deploy-commands`, the command override of the one-off deploy-commands task (M3 Task 12). It
// runs MOONRISE_DEPLOY_COMMANDS in order (or, ahead of it, the list --commands passes: how the command function runs
// a release's deploy commands, M5-D8, whatever config it cached), each without a shell, streams their output to the task's log stream, and
// stops at the first failure with that command's exit code. The operator reads these lines from the log stream:
//   {"moonrise":"deploy-command","event":"started","index":0,"count":2,"command":"php artisan migrate --force"}
//   {"moonrise":"deploy-command","event":"finished","index":0,"count":2,"command":"...","exit":0,"seconds":1.52}
//   {"moonrise":"deploy-commands","outcome":"succeeded"|"failed"|"stopped"|"invalid","exit":0,"ran":2,"count":2}
// StopTask (the deadline) sends SIGTERM: it is passed to the running command, nothing after it runs, and this exits
// 128 + the signal. A missing or malformed list runs nothing and exits EXIT_INVALID.

namespace Moonrise\Runtime\Console;

use Illuminate\Console\Command;
use Illuminate\Contracts\Config\Repository as Config;
use InvalidArgumentException;
use Moonrise\Runtime\Deploy\DeployCommandList;
use Moonrise\Runtime\Logging\LogLine;
use Moonrise\Runtime\Logging\OutputMask;
use Symfony\Component\Process\Process;

final class DeployCommandsCommand extends Command
{
    /** EX_CONFIG: the task was launched without a usable command list. */
    public const int EXIT_INVALID = 78;

    protected $signature = 'moonrise:deploy-commands {--commands= : The JSON list of commands to run, ahead of MOONRISE_DEPLOY_COMMANDS}';

    protected $description = 'Run the release\'s deploy commands in order, stopping at the first failure';

    private ?Process $running = null;

    private ?int $stopSignal = null;

    private ?OutputMask $mask = null;

    public function handle(Config $config, LogLine $log): int
    {
        try {
            $commands = DeployCommandList::fromSetting($this->option('commands') ?? $config->get('moonrise.deploy.commands'), artisanOnly: isset($_SERVER['LAMBDA_TASK_ROOT']))->commands;
        } catch (InvalidArgumentException $exception) {
            $this->error($exception->getMessage());
            $log->write('deploy-commands', ['outcome' => 'invalid', 'exit' => self::EXIT_INVALID, 'ran' => 0, 'count' => 0]);

            return self::EXIT_INVALID;
        }

        $this->mask = OutputMask::ofThisProcess();
        $this->passStopSignalsOn();

        return $this->runInOrder($commands, $log);
    }

    /** @param list<non-empty-list<string>> $commands */
    private function runInOrder(array $commands, LogLine $log): int
    {
        $count = count($commands);

        foreach ($commands as $index => $command) {
            $exit = $this->runOne($command, $index, $count, $log);

            if ($this->stopSignal !== null || $exit !== 0) {
                return $this->finish($log, $this->stopSignal !== null ? 'stopped' : 'failed', $this->stopSignal !== null ? 128 + $this->stopSignal : $exit, $index + 1, $count);
            }
        }

        return $this->finish($log, 'succeeded', 0, $count, $count);
    }

    /** @param non-empty-list<string> $command */
    private function runOne(array $command, int $index, int $count, LogLine $log): int
    {
        $line = ['index' => $index, 'count' => $count, 'command' => DeployCommandList::display(array_map(($this->mask ?? new OutputMask([]))->apply(...), $command))];
        $log->write('deploy-command', ['event' => 'started', ...$line]);
        $startedAt = microtime(true);

        $this->running = new Process($command, $this->laravel->basePath(), null, null, null);
        $this->running->run(fn (string $type, string $output) => $type === Process::ERR ? fwrite(STDERR, $output) : $this->output->write($output));
        $exit = $this->running->getExitCode() ?? 1;
        $this->running = null;

        $log->write('deploy-command', ['event' => 'finished', ...$line, 'exit' => $exit, 'seconds' => round(microtime(true) - $startedAt, 3)]);

        return $exit;
    }

    private function finish(LogLine $log, string $outcome, int $exit, int $ran, int $count): int
    {
        $log->write('deploy-commands', ['outcome' => $outcome, 'exit' => $exit, 'ran' => $ran, 'count' => $count]);

        return $exit;
    }

    private function passStopSignalsOn(): void
    {
        if (! extension_loaded('pcntl')) {
            return;
        }

        $this->trap([SIGTERM, SIGINT], function (int $signal): void {
            $this->stopSignal = $signal;
            $this->running?->signal($signal);
        });
    }
}
