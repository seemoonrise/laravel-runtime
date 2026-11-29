<?php

// Run as a separate process: prints the busy markers under <state dir>/busy whose flock another process holds right
// now, as a JSON list of file names. Uses raw flock, independent of the code under test.

$held = [];

foreach (glob($argv[1].'/busy/*.lock') ?: [] as $file) {
    $handle = fopen($file, 'c');

    if (flock($handle, LOCK_EX | LOCK_NB)) {
        flock($handle, LOCK_UN);
    } else {
        $held[] = basename($file);
    }

    fclose($handle);
}

echo json_encode($held);
