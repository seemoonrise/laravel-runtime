<?php

// Thrown when the live release can't be read. Callers must treat this as "keep serving", never as "retire".

namespace Moonrise\Runtime\Drain\Exceptions;

use RuntimeException;

final class LiveReleaseUnknown extends RuntimeException {}
