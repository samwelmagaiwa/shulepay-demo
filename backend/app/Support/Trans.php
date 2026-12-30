<?php

namespace App\Support;

use Illuminate\Support\Facades\Lang;

/**
 * Translates a stored value (a payroll status, a payment method…) for printing, falling
 * back to a readable form of the raw value when no translation exists — a new status
 * added later still prints sensibly instead of showing a translation key.
 */
class Trans
{
    public static function value(string $group, ?string $value): string
    {
        if ($value === null || $value === '') {
            return '';
        }

        $key = "pdf.{$group}.{$value}";

        return Lang::has($key) ? __($key) : ucfirst(str_replace('_', ' ', $value));
    }
}
