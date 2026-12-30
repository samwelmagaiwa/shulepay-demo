<?php

namespace App\Http\Controllers\Superadmin;

use App\Http\Controllers\Controller;
use App\Models\PlatformSetting;
use App\Services\AuditLogger;
use App\Services\PlatformProfile;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Company details and terms the superadmin controls: they appear on the service agreement
 * and in the SMS sent to schools. Leaving a field empty goes back to the .env default.
 */
final class PlatformSettingsController extends Controller
{
    /** GET /superadmin/platform-settings */
    public function show(): JsonResponse
    {
        return response()->json($this->payload());
    }

    /** PUT /superadmin/platform-settings */
    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'company_name' => ['nullable', 'string', 'max:120'],
            'address' => ['nullable', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:20', 'regex:/^\+?[0-9][0-9 ()\-]{5,18}$/'],
            'email' => ['nullable', 'email:rfc', 'max:120'],
            'tin' => ['nullable', 'string', 'max:20', 'regex:/^[0-9A-Za-z][0-9A-Za-z\-]{3,19}$/'],
            'payment_due_days' => ['nullable', 'integer', 'min:1', 'max:60'],
        ], [
            'phone.regex' => __('messages.platform_phone_invalid'),
            'tin.regex' => __('messages.platform_tin_invalid'),
        ]);

        $before = PlatformProfile::saved();
        $changed = [];

        foreach (array_keys(PlatformProfile::FIELDS) as $key) {
            if (! array_key_exists($key, $data)) {
                continue;
            }
            $value = is_string($data[$key]) ? trim($data[$key]) : $data[$key];

            if ($value === null || $value === '') {
                PlatformSetting::where('key', $key)->delete();
            } else {
                PlatformSetting::updateOrCreate(['key' => $key], ['value' => (string) $value, 'updated_by' => $request->user()->id]);
            }
            if ((string) ($before[$key] ?? '') !== (string) ($value ?? '')) {
                $changed[] = $key;
            }
        }

        if ($changed) {
            AuditLogger::log('platform_settings.updated', null, ['fields' => $changed]);
        }

        return response()->json($this->payload());
    }

    private function payload(): array
    {
        $saved = PlatformProfile::saved();
        $values = PlatformProfile::values();
        $defaults = [];
        foreach (PlatformProfile::FIELDS as $key => $path) {
            $defaults[$key] = config($path);
        }

        return [
            'data' => array_map(fn ($v) => $v ?? '', array_intersect_key($saved, $values) + array_fill_keys(array_keys($values), '')),
            'effective' => $values,
            'defaults' => $defaults,
            'product' => config('agreements.provider.product'),
        ];
    }
}
