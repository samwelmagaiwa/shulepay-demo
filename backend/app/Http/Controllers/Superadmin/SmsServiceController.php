<?php

namespace App\Http\Controllers\Superadmin;

use App\Http\Controllers\Controller;
use App\Models\School;
use App\Models\SchoolSmsSetting;
use App\Services\AuditLogger;
use App\Services\Sms\SmsBalance;
use App\Services\Sms\SmsGateways;
use App\Services\Sms\SmsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Superadmin control of each school's SMS arrangement.
 *
 * Only the superadmin touches provider credentials, so a sender ID is always one the
 * platform operator registered. The keys are write-only: they go in, they never come out.
 */
final class SmsServiceController extends Controller
{
    /** GET /superadmin/sms-service */
    public function index(): JsonResponse
    {
        $settings = SchoolSmsSetting::all()->keyBy('school_id');

        $schools = School::orderBy('name')->get(['id', 'name', 'slug', 'is_active'])
            ->map(fn (School $school) => $this->present($school, $settings->get($school->id)));

        return response()->json([
            'platform' => [
                'driver' => config('sms.driver'),
                'sender_id' => config('sms.driver') === 'beem' ? config('sms.beem.sender_name') : config('sms.kilakona.sender_id'),
                'enabled' => (bool) config('sms.enabled'),
                'scheduled_enabled' => (bool) config('sms.scheduled_enabled'),
            ],
            'data' => $schools,
        ]);
    }

    /**
     * GET /superadmin/sms-service/balances
     *
     * Asks each provider how many messages are left. Kept apart from the list so the table
     * shows at once and the (slower) provider answers fill in after. ?fresh=1 skips the cache.
     */
    public function balances(Request $request): JsonResponse
    {
        $fresh = $request->boolean('fresh');

        $schools = [];
        foreach (SchoolSmsSetting::all() as $setting) {
            if ($setting->mode === SchoolSmsSetting::MODE_CUSTOM || $setting->hasKeys()) {
                $schools[$setting->school_id] = SmsBalance::forOwnAccount($setting, $fresh) + ['low' => false];
                $schools[$setting->school_id]['low'] = SmsBalance::isLow($schools[$setting->school_id]['remaining']);
            }
        }

        $platform = SmsBalance::platform($fresh);
        $platform['low'] = SmsBalance::isLow($platform['remaining']);

        return response()->json(['platform' => $platform, 'data' => $schools]);
    }

    /** PUT /superadmin/schools/{school}/sms-service */
    public function update(Request $request, School $school): JsonResponse
    {
        $data = $request->validate([
            'mode' => ['required', Rule::in([SchoolSmsSetting::MODE_PLATFORM, SchoolSmsSetting::MODE_CUSTOM, SchoolSmsSetting::MODE_DISABLED])],
            'provider' => ['sometimes', 'nullable', Rule::in(SchoolSmsSetting::PROVIDERS)],
            'sender_id' => ['sometimes', 'nullable', 'regex:/^[A-Za-z0-9 ]{3,11}$/'],
            'api_key' => ['sometimes', 'nullable', 'string', 'max:255'],
            'secret_key' => ['sometimes', 'nullable', 'string', 'max:255'],
        ], [
            'sender_id.regex' => __('messages.sms_sender_id_invalid'),
        ]);

        $setting = SchoolSmsSetting::firstOrNew(['school_id' => $school->id]);
        $before = ['mode' => $setting->mode, 'provider' => $setting->provider, 'sender_id' => $setting->sender_id];

        // The account details a test send vouched for. Changing any of them voids that proof.
        $accountChanged = false;
        foreach (['provider', 'sender_id'] as $field) {
            if (array_key_exists($field, $data) && ($data[$field] ?? null) !== $setting->{$field}) {
                $setting->{$field} = $data[$field] ?: null;
                $accountChanged = true;
            }
        }
        // A blank key means "keep the one on file".
        foreach (['api_key', 'secret_key'] as $field) {
            if (filled($data[$field] ?? null)) {
                $setting->{$field} = trim($data[$field]);
                $accountChanged = true;
            }
        }
        if ($accountChanged) {
            $setting->verified_at = null;
            $setting->last_error = null;
        }

        $revertedToPlatform = false;
        if ($data['mode'] === SchoolSmsSetting::MODE_CUSTOM) {
            if (blank($setting->provider) || blank($setting->sender_id) || ! $setting->hasKeys()) {
                return $this->refuse(__('messages.sms_custom_account_incomplete'));
            }
            if ($setting->verified_at === null) {
                // Details just changed: keep them, but the school goes back to the shared account
                // until they have been tested, rather than sending from an untested account.
                if (! $accountChanged) {
                    return $this->refuse(__('messages.sms_custom_account_not_tested'));
                }
                $data['mode'] = SchoolSmsSetting::MODE_PLATFORM;
                $revertedToPlatform = true;
            }
        }

        $setting->mode = $data['mode'];
        $setting->updated_by = $request->user()->id;
        $setting->save();

        AuditLogger::log('sms_service.updated', $school, [
            'before' => $before,
            'after' => ['mode' => $setting->mode, 'provider' => $setting->provider, 'sender_id' => $setting->sender_id, 'keys_replaced' => $accountChanged],
        ]);

        return response()->json(['data' => $this->present($school, $setting), 'reverted_to_platform' => $revertedToPlatform]);
    }

    /** POST /superadmin/schools/{school}/sms-service/test */
    public function test(Request $request, School $school): JsonResponse
    {
        $data = $request->validate(['phone' => ['required', 'regex:/^\+?[0-9]{9,15}$/']]);

        $setting = SchoolSmsSetting::where('school_id', $school->id)->first();
        if (! $setting || ! $setting->hasKeys() || blank($setting->provider) || blank($setting->sender_id)) {
            return $this->refuse(__('messages.sms_custom_account_incomplete'));
        }
        if (! config('sms.enabled')) {
            return $this->refuse(__('messages.sms_globally_disabled'));
        }

        $gateway = SmsGateways::custom($setting);
        $ok = (new SmsService($gateway))->send($data['phone'], "ShulePay test: SMS for {$school->name} is working.");
        $error = $ok ? null : (property_exists($gateway, 'lastError') ? ($gateway->lastError ?? 'The provider did not accept the message.') : 'The provider did not accept the message.');

        $setting->forceFill([
            'last_tested_at' => now(),
            'last_error' => $error,
            'verified_at' => $ok ? now() : null,
        ])->save();

        AuditLogger::log('sms_service.tested', $school, ['ok' => $ok]);

        return response()->json(['ok' => $ok, 'error' => $error, 'data' => $this->present($school, $setting)], $ok ? 200 : 422);
    }

    private function refuse(string $message): JsonResponse
    {
        return response()->json(['message' => $message], 422);
    }

    private function present(School $school, ?SchoolSmsSetting $s): array
    {
        return [
            'school_id' => $school->id,
            'name' => $school->name,
            'slug' => $school->slug,
            'is_active' => (bool) $school->is_active,
            'mode' => $s?->mode ?? SchoolSmsSetting::MODE_DISABLED,
            'provider' => $s?->provider,
            'sender_id' => $s?->sender_id,
            'has_keys' => $s?->hasKeys() ?? false,
            'api_key_hint' => $s?->apiKeyHint(),
            'verified_at' => $s?->verified_at?->toDateTimeString(),
            'last_tested_at' => $s?->last_tested_at?->toDateTimeString(),
            'last_error' => $s?->last_error,
            'sent_count' => (int) ($s?->sent_count ?? 0),
        ];
    }
}
