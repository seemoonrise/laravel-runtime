<?php

use Moonrise\Runtime\Drain\ProtectionGate;

// Run as a separate process: does what the drain coordinator does to drop protection, with the real ProtectionGate:
// takes the EXCLUSIVE gate lock, writes "<state dir>.held", holds it for <seconds>, records "unprotected", lets go.

require dirname(__DIR__, 3).'/vendor/autoload.php';

[, $directory, $seconds] = $argv;

(new ProtectionGate($directory))->withExclusiveLock(function () use ($directory, $seconds, &$gate): void {
    touch($directory.'.held');
    usleep((int) ((float) $seconds * 1_000_000));
    (new ProtectionGate($directory))->recordProtectedUntil(null);
});
