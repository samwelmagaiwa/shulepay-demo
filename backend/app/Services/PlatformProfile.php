<?php

namespace App\Services;

use App\Models\PlatformSetting;

/**
 * The company details and terms the platform operator controls from the superadmin screen.
 *
 * The superadmin's saved value wins; where none is saved the .env default in config/agreements.php
 * is used, so existing installs keep working untouched.
 */
final class PlatformProfile
{
    /** Editable keys and the config path holding each default. */
    public const FIELDS = [
        'company_name' => 'agreements.provider.name',
        'address' => 'agreements.provider.address',
        'phone' => 'agreements.provider.phone',
        'email' => 'agreements.provider.email',
        'tin' => 'agreements.provider.tin',
        'payment_due_days' => 'agreements.payment_due_days',
    ];

    /** @return array<string, string|int|null> saved overrides only */
    public static function saved(): array
    {
        return PlatformSetting::whereIn('key', array_keys(self::FIELDS))->pluck('value', 'key')->all();
    }

    /** @return array<string, string|int> effective values (saved, else default) */
    public static function values(): array
    {
        $saved = self::saved();
        $out = [];
        foreach (self::FIELDS as $key => $configPath) {
            $value = $saved[$key] ?? null;
            $out[$key] = ($value === null || $value === '') ? config($configPath) : $value;
        }
        $out['payment_due_days'] = (int) $out['payment_due_days'];

        return $out;
    }

    /** The service provider block used in the agreement. */
    public static function provider(): array
    {
        $v = self::values();

        return [
            'name' => $v['company_name'],
            'product' => config('agreements.provider.product'),
            'address' => $v['address'],
            'phone' => $v['phone'],
            'email' => $v['email'],
            'tin' => $v['tin'],
        ];
    }

    public static function paymentDueDays(): int
    {
        return self::values()['payment_due_days'];
    }
}
