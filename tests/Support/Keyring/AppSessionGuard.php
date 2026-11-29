<?php

// Test guard: an app's own session guard.

namespace Moonrise\Runtime\Tests\Support\Keyring;

use Illuminate\Auth\SessionGuard;

final class AppSessionGuard extends SessionGuard {}
