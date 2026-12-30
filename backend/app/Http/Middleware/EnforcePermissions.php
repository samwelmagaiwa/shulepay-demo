<?php

namespace App\Http\Middleware;

use App\Services\Access\PermissionEnforcement;
use Closure;
use Illuminate\Http\Request;

/** Applies the school's "enforce permissions" switch; see PermissionEnforcement. */
class EnforcePermissions
{
    public function handle(Request $request, Closure $next): mixed
    {
        $user = $request->user();

        if ($user && PermissionEnforcement::enabled() && ! $user->hasAnyRole(['admin', 'superadmin'])) {
            PermissionEnforcement::ensureSeeded();
            $needed = PermissionEnforcement::required($request);
            if ($needed !== null && ! $user->hasPermissionTo($needed)) {
                return response()->json(['message' => __('messages.access_denied_permission')], 403);
            }
        }

        return $next($request);
    }
}
