<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

class EnsureUserIsActive
{
    public function handle(Request $request, Closure $next): mixed
    {
        $user = auth('sanctum')->user();

        if ($user && ! $user->is_active) {
            // Revoke all tokens so re-login is forced after reactivation
            $user->tokens()->delete();

            return response()->json([
                'message' => __('messages.your_account_has_been_deactivated_please_contact'),
                'code' => 'ACCOUNT_DEACTIVATED',
            ], 403);
        }

        return $next($request);
    }
}
