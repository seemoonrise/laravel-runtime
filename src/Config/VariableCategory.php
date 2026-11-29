<?php

// Why an environment name in moonrise-variables.json is not freely the app's (M3-D9).

namespace Moonrise\Runtime\Config;

enum VariableCategory: string
{
    /** Moonrise, AWS, ECS, Lambda, the OS or an image sets it: refused at save and refused in a bundle by the loader. */
    case Always = 'always';

    /** Moonrise sets it while the environment's database is managed: refused at save while it is. */
    case ManagedDatabase = 'managed-database';

    /** Moonrise sets it while the environment's cache is managed: refused at save while it is. */
    case ManagedCache = 'managed-cache';

    /** Moonrise sets it while the environment's default bucket is managed (M6-D1): refused at save while it is. */
    case ManagedBucket = 'managed-bucket';

    /** Moonrise sets it while it runs the environment's Reverb (M6-D4): refused at save while it does; an app on its own Reverb sets them itself. */
    case ManagedReverb = 'managed-reverb';

    /** Moonrise sets a default; a saved value replaces it, and the compiler then leaves its own out. */
    case Overridable = 'overridable';

    /** Moonrise sets it while the spec routes any queue (M5-D2): refused at save while it does. */
    case RoutedQueues = 'routed-queues';
}
