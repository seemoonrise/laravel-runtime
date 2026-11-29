<?php

// Where one worker task is in its life (M3-D15): serving idle and unprotected, serving under protection because a
// consumer is busy or asked for it, retiring once a newer release is live, retired; stopping and stopped when the task
// was asked to stop; or its workers gone with no stop asked for.

namespace Moonrise\Runtime\Drain;

enum DrainState: string
{
    /** No newer release is live and no consumer is busy or waiting: no protection, so ECS may scale the task in. */
    case ServingIdle = 'serving (idle, unprotected)';

    /** No newer release is live, and a consumer is busy, asked for protection, or finished within the idle grace. */
    case ServingProtected = 'serving (protected)';

    /** A newer release is live: the workers were told to stop; protection is kept only while a job was in flight. */
    case Retiring = 'retiring';

    /** A newer release is live and the workers are gone: protection dropped, ECS may stop the task now. */
    case Retired = 'retired';

    /** The task was asked to stop (SIGTERM or SIGINT, StopRequest): the workers were told to, and finish what they hold. */
    case Stopping = 'stopping (the task was asked to stop)';

    /** The task was asked to stop and its workers are gone: protection dropped, a clean stop. */
    case Stopped = 'stopped (asked to stop; the workers finished)';

    /** The workers exited on their own while the task was serving, with no stop asked for: the task should be replaced. */
    case WorkersExited = 'workers exited';
}
