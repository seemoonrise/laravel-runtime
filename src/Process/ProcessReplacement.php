<?php

// Replaces this process with a command (pcntl_exec), keeping the pid, with exactly the given environment. A bare
// command name is looked up on that environment's PATH, as a shell would.

namespace Moonrise\Runtime\Process;

use Moonrise\Runtime\Process\Exceptions\CommandNotStarted;

final readonly class ProcessReplacement implements ReplacesProcess
{
    /**
     * @param  non-empty-list<string>  $command
     * @param  array<string, string>  $environment
     *
     * @throws CommandNotStarted when the command cannot be run; on success this never returns
     */
    public function replaceWith(array $command, array $environment): never
    {
        $path = $this->resolve($command[0], $environment['PATH'] ?? '');

        pcntl_exec($path, array_slice($command, 1), $environment);

        throw CommandNotStarted::because("could not run {$path}: ".pcntl_strerror(pcntl_get_last_error()));
    }

    private function resolve(string $command, string $searchPath): string
    {
        if (str_contains($command, '/')) {
            return $command;
        }

        foreach (explode(':', $searchPath) as $directory) {
            $candidate = rtrim($directory === '' ? '.' : $directory, '/').'/'.$command;

            if (is_file($candidate) && is_executable($candidate)) {
                return $candidate;
            }
        }

        throw CommandNotStarted::because("{$command} was not found on PATH.");
    }
}
