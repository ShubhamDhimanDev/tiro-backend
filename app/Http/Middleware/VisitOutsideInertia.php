<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * The login form is an Inertia request, so after signing in the browser
 * follows the redirect back to `/oauth/authorize` inside that same XHR. The
 * OAuth flow ends on another site, which an XHR cannot follow, so ask the
 * Inertia client to open the URL as a normal page visit instead.
 */
class VisitOutsideInertia
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->isMethod('GET') && $request->header('X-Inertia')) {
            return Inertia::location($request->fullUrl());
        }

        return $next($request);
    }
}
