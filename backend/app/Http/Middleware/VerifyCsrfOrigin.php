<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * CSRF defence for cookie-authenticated API requests.
 *
 * Bearer-token requests (Authorization header) are inherently CSRF-safe because
 * cross-site requests cannot set custom headers without a CORS preflight, which
 * the CORS middleware already rejects for disallowed origins.
 *
 * Cookie-authenticated requests (shulepay_session httpOnly cookie) need an extra
 * check because browsers auto-send cookies on cross-site requests (modulo
 * SameSite=Lax, which covers cross-SITE but not cross-subdomain within the same
 * eTLD+1). We require the custom X-Requested-With header, which simple HTML forms
 * and cross-origin fetches cannot set without a CORS preflight.
 *
 * Skipped for requests that already carry an Authorization header (the standard
 * Bearer token flow) and for safe read-only methods (GET, HEAD, OPTIONS).
 */
class VerifyCsrfOrigin
{
    private const SAFE_METHODS = ['GET', 'HEAD', 'OPTIONS'];

    public function handle(Request $request, Closure $next): Response
    {
        if (in_array($request->method(), self::SAFE_METHODS, true)) {
            return $next($request);
        }

        // CSRF only matters when the session cookie is present (the attacker needs
        // the victim to already be authenticated). Unauthenticated requests (login,
        // 2FA, password reset) carry no cookie and are safe to pass through.
        if (! $request->hasCookie('shulepay_session')) {
            return $next($request);
        }

        // For cookie-authenticated state-changing requests, require X-Requested-With.
        // Axios sets this automatically; plain HTML forms and cross-origin fetches
        // cannot set custom headers without a CORS preflight (which we already block).
        if (! $request->headers->has('X-Requested-With')) {
            return response()->json(['message' => 'CSRF validation failed.'], 403);
        }

        return $next($request);
    }
}
