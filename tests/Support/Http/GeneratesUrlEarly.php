<?php

// Test middleware: generates a URL before Moonrise's edge middleware has chosen the request's host, the way an app's own early middleware or a lazily booted provider might, so the URL generator caches the internal host as its root.

namespace Moonrise\Runtime\Tests\Support\Http;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class GeneratesUrlEarly
{
    public function handle(Request $request, Closure $next): Response
    {
        url('/early');

        return $next($request);
    }
}
