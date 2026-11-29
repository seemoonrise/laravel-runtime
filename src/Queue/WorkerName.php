<?php

// The name this process's queue worker runs as, read from its command line as Laravel reads it: queue:work's
// --name option, default "default" (Laravel 12 Queue/Console/WorkCommand.php:35,146; Laravel 13 :38,150). Horizon's
// horizon:work extends that command and its supervisors pass --name={workersName} (Horizon QueueCommandString.php:
// 15-16). Null for any other command: only those two run a Worker.

namespace Moonrise\Runtime\Queue;

final class WorkerName
{
    private const array WORKER_COMMANDS = ['queue:work', 'horizon:work'];

    private const string DEFAULT_NAME = 'default';

    /** @param list<string> $argv the process's argv, the script first */
    public static function fromArgv(array $argv): ?string
    {
        $arguments = array_slice($argv, 1);

        if (! in_array(self::command($arguments), self::WORKER_COMMANDS, true)) {
            return null;
        }

        return self::nameOption($arguments) ?? self::DEFAULT_NAME;
    }

    /** @param list<string> $arguments */
    private static function command(array $arguments): ?string
    {
        foreach ($arguments as $argument) {
            if (! str_starts_with($argument, '-')) {
                return $argument;
            }
        }

        return null;
    }

    /** @param list<string> $arguments */
    private static function nameOption(array $arguments): ?string
    {
        foreach ($arguments as $position => $argument) {
            if (str_starts_with($argument, '--name=')) {
                return substr($argument, strlen('--name='));
            }

            if ($argument === '--name') {
                return $arguments[$position + 1] ?? self::DEFAULT_NAME;
            }
        }

        return null;
    }
}
