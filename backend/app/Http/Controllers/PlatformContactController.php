<?php

namespace App\Http\Controllers;

use App\Services\PlatformProfile;
use Illuminate\Http\JsonResponse;

/**
 * How to reach the platform operator. Public on purpose: a school whose account is
 * blocked for non-payment cannot log in, but still has to see who to call.
 * Only what the company prints on its own agreements: name, phone, email.
 */
final class PlatformContactController extends Controller
{
    /** GET /platform/contact */
    public function show(): JsonResponse
    {
        $v = PlatformProfile::values();

        return response()->json([
            'name' => $v['company_name'],
            'phone' => $v['phone'] ?: null,
            'email' => $v['email'] ?: null,
        ]);
    }
}
