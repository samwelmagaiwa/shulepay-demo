<?php

namespace App\Services\Sms;

use App\Models\School;
use App\Models\SchoolSmsSetting;
use Illuminate\Support\Facades\Cache;

/**
 * How many messages are left on the account a school sends from.
 *
 * Asks the provider, and remembers the answer for a few minutes so a page full of
 * schools (or a header polling every minute) does not hit the provider each time.
 * Cache keys use ids and timestamps only, never a credential.
 */
final class SmsBalance
{
    private const TTL_OK = 300;

    private const TTL_FAILED = 60;

    /** @return array{remaining: ?int, error: ?string, checked_at: ?string, shared: bool} */
    public static function forSchool(School $school, ?SchoolSmsSetting $setting = null, bool $fresh = false): array
    {
        $setting ??= SchoolSmsSetting::where('school_id', $school->id)->first();

        $own = $setting && $setting->mode === SchoolSmsSetting::MODE_CUSTOM && $setting->hasKeys();
        if (! $own && ! ($setting && $setting->mode === SchoolSmsSetting::MODE_PLATFORM)) {
            return self::empty();
        }

        return $own
            ? self::lookup('sms-balance:school:'.$school->id.':'.($setting->updated_at?->timestamp ?? 0), SmsGateways::custom($setting), false, $fresh)
            : self::platform($fresh);
    }

    /** A school's own account that has keys saved, whatever mode it is in: for the superadmin's table. */
    public static function forOwnAccount(SchoolSmsSetting $setting, bool $fresh = false): array
    {
        if (! $setting->hasKeys()) {
            return self::empty();
        }

        return self::lookup('sms-balance:school:'.$setting->school_id.':'.($setting->updated_at?->timestamp ?? 0), SmsGateways::custom($setting), false, $fresh);
    }

    public static function platform(bool $fresh = false): array
    {
        return self::lookup('sms-balance:platform', SmsGateways::platform(), true, $fresh);
    }

    private static function lookup(string $key, SmsGatewayInterface $gateway, bool $shared, bool $fresh): array
    {
        if ($fresh) {
            Cache::forget($key);
        }

        return Cache::remember($key, self::TTL_OK, function () use ($gateway, $shared, $key) {
            if (! $gateway instanceof ReportsBalance) {
                return ['remaining' => null, 'error' => null, 'checked_at' => null, 'shared' => $shared];
            }

            $remaining = $gateway->balance();
            $result = [
                'remaining' => $remaining,
                'error' => $remaining === null ? ($gateway->lastError ?? 'The provider did not return a balance.') : null,
                'checked_at' => now()->toDateTimeString(),
                'shared' => $shared,
            ];

            // A failed check is remembered only briefly, so a fixed key shows up quickly.
            if ($remaining === null) {
                Cache::put($key, $result, self::TTL_FAILED);
            }

            return $result;
        });
    }

    public static function isLow(?int $remaining): bool
    {
        return $remaining !== null && $remaining <= (int) config('sms.low_balance', 100);
    }

    private static function empty(): array
    {
        return ['remaining' => null, 'error' => null, 'checked_at' => null, 'shared' => false];
    }
}
