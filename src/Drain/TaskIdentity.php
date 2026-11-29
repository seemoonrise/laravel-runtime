<?php

// Which ECS task this process runs in, for the lines the control plane reads back (worker-ready, job attempts).

namespace Moonrise\Runtime\Drain;

interface TaskIdentity
{
    /** The task's ARN, or null while it cannot be known. */
    public function taskArn(): ?string;
}
