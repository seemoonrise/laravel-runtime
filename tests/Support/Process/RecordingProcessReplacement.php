<?php

// Test double for ReplacesProcess: records the command instead of becoming it, then stops the caller the only way
// a never-returning call can, by throwing ProcessWasReplaced.

namespace Moonrise\Runtime\Tests\Support\Process;

use Moonrise\Runtime\Process\ReplacesProcess;

final class RecordingProcessReplacement implements ReplacesProcess
{
    /** @var list<string>|null */
    public ?array $command = null;

    /** @var array<string, string> */
    public array $environment = [];

    public function replaceWith(array $command, array $environment): never
    {
        $this->command = $command;
        $this->environment = $environment;

        throw new ProcessWasReplaced;
    }
}
