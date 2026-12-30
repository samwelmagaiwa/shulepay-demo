<?php

namespace App\Http\Controllers\Sms;

use App\Http\Controllers\Controller;
use App\Models\SchoolSmsSetting;
use App\Services\Sms\SmsBalance;
use App\Support\Tenant;
use Illuminate\Http\JsonResponse;

/**
 * What the school's own finance staff may see about their SMS: how many were sent and,
 * when the school sends from its own provider account, how many are left.
 * A school on the shared ShulePay account has no balance of its own, so none is shown
 * (the shared pool is the platform's business, not the school's).
 */
final class SmsBalanceController extends Controller
{
    /** GET /sms/balance */
    public function show(): JsonResponse
    {
        $school = Tenant::school();
        $setting = $school ? SchoolSmsSetting::where('school_id', $school->id)->first() : null;

        $mode = $setting?->mode ?? SchoolSmsSetting::MODE_DISABLED;
        $remaining = null;
        if ($school && $mode === SchoolSmsSetting::MODE_CUSTOM) {
            $remaining = SmsBalance::forSchool($school, $setting)['remaining'];
        }

        $sent = (int) ($setting?->sent_count ?? 0);

        return response()->json([
            'mode' => $mode,
            'sent' => $sent,
            'remaining' => $remaining,
            'total' => $remaining === null ? null : $sent + $remaining,
            'low' => SmsBalance::isLow($remaining),
        ]);
    }
}
