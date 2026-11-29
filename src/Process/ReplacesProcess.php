<?php

// Replaces the running process with another command, keeping its pid (and so its place as a process-group leader).

namespace Moonrise\Runtime\Process;

use Moonrise\Runtime\Process\Exceptions\CommandNotStarted;

interface ReplacesProcess
{
    /**
     * @param  non-empty-list<string>  $command
     * @param  array<string, string>  $environment  exactly the environment the command gets
     *
     * @throws CommandNotStarted when the command cannot be run; on success this never returns
     */
    public function replaceWith(array $command, array $environment): never;
}
