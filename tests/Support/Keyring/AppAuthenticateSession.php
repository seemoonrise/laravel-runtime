<?php

// Test middleware: an app's own AuthenticateSession.

namespace Moonrise\Runtime\Tests\Support\Keyring;

use Illuminate\Session\Middleware\AuthenticateSession;

final class AppAuthenticateSession extends AuthenticateSession {}
