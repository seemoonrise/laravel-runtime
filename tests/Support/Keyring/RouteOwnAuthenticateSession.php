<?php

// Test middleware: an AuthenticateSession subclass a route names by class (as Jetstream's routes do), which no
// container binding replaces.

namespace Moonrise\Runtime\Tests\Support\Keyring;

use Illuminate\Session\Middleware\AuthenticateSession;

final class RouteOwnAuthenticateSession extends AuthenticateSession {}
