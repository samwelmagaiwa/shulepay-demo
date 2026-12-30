<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Reads the Sanctum token from the httpOnly `shulepay_session` cookie and
 * injects it as an Authorization: Bearer header so the standard Sanctum guard
 * can authenticate the request without any changes to the guard itself.
 *
 * This runs before auth:sanctum in the API middleware group so that cookie-based
 * requests are authenticated identically to header-based requests.
 */
class AuthenticateFromCookie
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->bearerToken()) {
            // $request->cookie() reads the raw ParameterBag when EncryptCookies
            // is not in the middleware stack (API routes), so we get the raw token.
            $token = $request->cookie('shulepay_session');
            if ($token) {
                $request->headers->set('Authorization', 'Bearer '.$token);
            }
        }

        return $next($request);
    }
}
