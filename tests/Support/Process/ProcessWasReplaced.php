<?php

// Thrown by RecordingProcessReplacement where the real process would have become another command.

namespace Moonrise\Runtime\Tests\Support\Process;

use RuntimeException;

final class ProcessWasReplaced extends RuntimeException {}
