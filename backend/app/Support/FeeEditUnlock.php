<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * A short, single-use pass that lets one user change the defined fees.
 *
 * Fees decide what every new pupil is billed, so a logged-in browser left open is not
 * enough: the user proves they are the account holder by entering their password, the
 * server then holds a pass in the cache, and the save spends it. The pass lives on the
 * server, so nothing the browser sends can create one.
 *
 * The key carries the school as well as the user because tenant databases number their
 * users independently: user 5 of one school must never spend user 5 of another's pass.
 */
class FeeEditUnlock
{
    public const MINUTES = 5;

    public static function grant(Request $request): void
    {
        Cache::put(self::key($request), true, now()->addMinutes(self::MINUTES));
    }

    /** Spend the pass: true once, then false until the password is entered again. */
    public static function spend(Request $request): bool
    {
        $key = self::key($request);

        // Cache::pull is a read then a delete: the lock stops two saves sent together both reading it.
        return Cache::lock("{$key}:spend", 10)->get(fn () => Cache::pull($key) === true) === true;
    }

    public static function has(Request $request): bool
    {
        return Cache::get(self::key($request)) === true;
    }

    private static function key(Request $request): string
    {
        $school = $request->attributes->get('tenant_school')?->id
            ?? (app()->bound('active_school') ? app('active_school')?->id : null)
            ?? 0;

        return "primary_fees_unlock:{$school}:{$request->user()->id}";
    }
}
