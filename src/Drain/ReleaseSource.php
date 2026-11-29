<?php

// Tells a worker task which release is live right now (written by the deploy once the new release is serving).
// Releases are increasing integers, so a task can tell "a newer release replaced me" from "mine isn't live yet".

namespace Moonrise\Runtime\Drain;

use Moonrise\Runtime\Drain\Exceptions\LiveReleaseUnknown;

interface ReleaseSource
{
    /** @throws LiveReleaseUnknown when the live release can't be read */
    public function liveRelease(): int;
}
