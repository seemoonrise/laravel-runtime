<?php

// Deprecated alias (M4 Task 4): UseViewerHost replaced it, and does what it did for an environment that still has only
// MOONRISE_PUBLIC_URL. Kept for one release so an app that registered it by name keeps working; it delegates.

namespace Moonrise\Runtime\Http;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * @deprecated Since M4: Moonrise registers UseViewerHost on every request; remove this from your middleware.
 */
final readonly class UsePublicUrlForIncomingRequests
{
    public function __construct(private UseViewerHost $viewerHost) {}

    public function handle(Request $request, Closure $next): Response
    {
        return $this->viewerHost->handle($request, $next);
    }
}
