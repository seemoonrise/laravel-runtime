<?php

// Test middleware: an app's own session check that implements Laravel's AuthenticatesSessions contract without
// extending its AuthenticateSession, named by the auth.session alias.

namespace Moonrise\Runtime\Tests\Support\Keyring;

use Closure;
use Illuminate\Contracts\Session\Middleware\AuthenticatesSessions;
use Illuminate\Http\Request;

final class ContractAuthenticateSession implements AuthenticatesSessions
{
    public function handle(Request $request, Closure $next): mixed
    {
        return $next($request);
    }
}
