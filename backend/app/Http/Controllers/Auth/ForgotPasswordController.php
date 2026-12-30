<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\OtpCode;
use App\Models\User;
use App\Services\Sms\SmsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

class ForgotPasswordController extends Controller
{
    public function __construct(private SmsService $sms) {}

    /**
     * POST /api/auth/forgot-password
     * Send a 6-digit OTP to the user's registered phone number.
     */
    public function sendOtp(Request $request): JsonResponse
    {
        $request->validate([
            'email' => 'required|email|exists:users,email',
        ]);

        $user = User::where('email', $request->email)->firstOrFail();

        if (! $user->phone) {
            return response()->json([
                'message' => __('messages.no_phone_number_linked_to_this_account'),
            ], 422);
        }

        // Invalidate any previous unused OTPs
        OtpCode::where('user_id', $user->id)->whereNull('used_at')->update(['used_at' => now()]);

        $code = str_pad(random_int(0, 999999), 6, '0', STR_PAD_LEFT);

        OtpCode::create([
            'user_id' => $user->id,
            'code' => $code,
            'expires_at' => now()->addMinutes(10),
            'ip_address' => $request->ip(),
        ]);

        try {
            $masked = substr($user->phone, 0, -4).'****';
            $this->sms->platform()->send($user->phone, "ShulePay: Your password reset code is {$code}. Valid for 10 minutes. Do not share this code.");
        } catch (\Throwable) {
            // SMS failure logged silently — OTP is still created
        }

        return response()->json([
            'message' => __('messages.otp_sent_to_your_registered_phone_number'),
            'phone_hint' => substr($user->phone, 0, strlen($user->phone) - 4).'****',
            'expires_in' => 600,
        ]);
    }

    /**
     * POST /api/auth/verify-otp
     * Verify OTP code before allowing password reset.
     */
    public function verifyOtp(Request $request): JsonResponse
    {
        $request->validate([
            'email' => 'required|email|exists:users,email',
            'code' => 'required|string|size:6',
        ]);

        $user = User::where('email', $request->email)->firstOrFail();

        $otp = OtpCode::valid()
            ->where('user_id', $user->id)
            ->where('code', $request->code)
            ->latest()
            ->first();

        if (! $otp) {
            return response()->json(['message' => __('messages.invalid_or_expired_otp_code')], 422);
        }

        // Mark OTP as used
        $otp->update(['used_at' => now()]);

        // Issue a short-lived reset token (store in OTP table reuse — just a signed hash)
        $resetToken = hash('sha256', $user->id.$user->email.now()->timestamp.config('app.key'));

        // Store reset token as a special OTP entry valid for 15 minutes
        OtpCode::create([
            'user_id' => $user->id,
            'code' => $resetToken,
            'expires_at' => now()->addMinutes(15),
            'ip_address' => $request->ip(),
        ]);

        return response()->json([
            'message' => __('messages.otp_verified'),
            'reset_token' => $resetToken,
        ]);
    }

    /**
     * POST /api/auth/reset-password
     * Reset password using the token from verifyOtp.
     */
    public function resetPassword(Request $request): JsonResponse
    {
        $request->validate([
            'email' => 'required|email|exists:users,email',
            'reset_token' => 'required|string',
            'password' => 'required|string|min:8|confirmed',
        ]);

        $user = User::where('email', $request->email)->firstOrFail();

        $token = OtpCode::valid()
            ->where('user_id', $user->id)
            ->where('code', $request->reset_token)
            ->latest()
            ->first();

        if (! $token) {
            return response()->json(['message' => __('messages.reset_token_is_invalid_or_expired_please')], 422);
        }

        $token->update(['used_at' => now()]);

        $user->update([
            'password' => Hash::make($request->password),
            'must_change_password' => false,
        ]);

        return response()->json(['message' => __('messages.password_reset_successfully_you_can_now_log')]);
    }
}
