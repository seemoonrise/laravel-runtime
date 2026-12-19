<?php

// Why moonrise:data:load stops (R90), in plain words for the panel: a copy that is incomplete, damaged or not the one
// the dump reported, a download that cannot finish, or a target it will not touch. The message never holds a value
// from the data, a password or a URL's query string, and it never carries a previous exception (whose message could).

namespace Moonrise\Runtime\Data\Exceptions;

use RuntimeException;

final class DataLoadRefused extends RuntimeException {}
