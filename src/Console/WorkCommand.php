<?php

// `php artisan moonrise:work` becomes this worker task's queue worker in place: Horizon, or queue:work with the
// task's queues and options (ProcessManager, QueueWorkOptions). bin/moonrise-worker starts it as a process-group
// leader and writes its pid down; pcntl_exec keeps that pid, so the drain loop's PidFileWorkerControl signals and
// watches the worker itself. On success this command never returns.

namespace Moonrise\Runtime\Console;

use Illuminate\Console\Command;
use Illuminate\Contracts\Config\Repository as Config;
use InvalidArgumentException;
use Moonrise\Runtime\Drain\ProcessManager;
use Moonrise\Runtime\Process\Exceptions\CommandNotStarted;
use Moonrise\Runtime\Process\ReplacesProcess;
use Moonrise\Runtime\Queue\QueueWorkOptions;

final class WorkCommand extends Command
{
    protected $signature = 'moonrise:work';

    protected $description = "Become this worker task's queue worker (Horizon or queue:work), keeping this process id";

    public function handle(ReplacesProcess $process, Config $config): int
    {
        try {
            $command = $this->workerCommandLine($config);
            $this->info($this->startingLine($command));
            $process->replaceWith($command, getenv());
        } catch (InvalidArgumentException|CommandNotStarted $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }
    }

    /**
     * `Moonrise: starting <artisan arguments>`, then the PHP memory limit when one was set. The `-d` pair that sits
     * between the php binary and artisan stays out of the middle of the line (operators grep for it).
     *
     * @param  non-empty-list<string>  $command
     */
    private function startingLine(array $command): string
    {
        $setsMemoryLimit = ($command[1] ?? null) === '-d';
        $arguments = array_slice($command, $setsMemoryLimit ? 4 : 2);
        $line = 'Moonrise: starting '.implode(' ', $arguments);

        return $setsMemoryLimit ? $line.' (PHP '.str_replace('=', ' ', $command[2]).')' : $line;
    }

    /** @return non-empty-list<string> */
    private function workerCommandLine(Config $config): array
    {
        $manager = ProcessManager::fromSetting($config->get('moonrise.worker.process_manager'));

        return $manager->commandLine(
            PHP_BINARY,
            $this->laravel->basePath('artisan'),
            $this->queueWorkOptions($manager, $config),
            (string) ini_get('memory_limit'),
        );
    }

    private function queueWorkOptions(ProcessManager $manager, Config $config): ?QueueWorkOptions
    {
        if ($manager !== ProcessManager::QueueWork) {
            return null;
        }

        return QueueWorkOptions::fromSettings(
            (string) $config->get('moonrise.worker.queues'),
            $config->get('moonrise.worker.timeout'),
            $config->get('moonrise.worker.queue_work_options'),
        );
    }
}
