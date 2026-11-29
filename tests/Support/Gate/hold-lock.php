<?php

// Run as a separate process: takes a flock on <file> (exclusive or shared), writes "<file>.held" once it has it,
// then holds it for <seconds> (or until killed). Uses raw flock, independent of the code under test.

[, $file, $mode, $seconds] = $argv;

@mkdir(dirname($file), 0700, true);
$handle = fopen($file, 'c');
flock($handle, $mode === 'shared' ? LOCK_SH : LOCK_EX);
touch($file.'.held');
usleep((int) ((float) $seconds * 1_000_000));
