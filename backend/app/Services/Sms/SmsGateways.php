<?php

namespace App\Services\Sms;

use App\Models\School;
use App\Models\SchoolSmsSetting;

/**
 * Decides which account an SMS leaves from.
 *
 *  - no school (central / superadmin work): the platform's own account
 *  - a school with no settings row: nothing is sent. SMS is off until the superadmin
 *    switches it on, so a newly provisioned school never sends from the shared account unasked.
 *  - mode "platform": the platform's shared account (config / .env)
 *  - mode "custom": the school's own provider account and sender ID. If that account is
 *    incomplete or fails, the message fails. It never silently borrows the platform's
 *    sender name and credits.
 *  - mode "disabled": nothing is sent.
 */
final class SmsGateways
{
    public static function platform(): SmsGatewayInterface
    {
        return match (config('sms.driver')) {
            'beem' => new BeemGateway,
            default => new KilakonaGateway,
        };
    }

    public static function forSchool(?School $school): SmsGatewayInterface
    {
        if ($school === null) {
            return self::platform();
        }

        $setting = SchoolSmsSetting::where('school_id', $school->id)->first();

        return match ($setting?->mode) {
            SchoolSmsSetting::MODE_PLATFORM => self::platform(),
            SchoolSmsSetting::MODE_CUSTOM => self::custom($setting),
            default => new BlockedGateway('SMS is switched off for this school.'),
        };
    }

    /** The school's own account. Used for sending and, directly, by the superadmin's test button. */
    public static function custom(SchoolSmsSetting $setting): SmsGatewayInterface
    {
        if (! $setting->hasKeys() || ! in_array($setting->provider, SchoolSmsSetting::PROVIDERS, true) || blank($setting->sender_id)) {
            return new BlockedGateway('This school\'s own SMS account is incomplete.');
        }

        $credentials = SmsCredentials::fromSetting($setting);

        return $setting->provider === 'beem' ? new BeemGateway($credentials) : new KilakonaGateway($credentials);
    }
}
