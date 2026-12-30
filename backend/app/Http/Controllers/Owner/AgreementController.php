<?php

namespace App\Http\Controllers\Owner;

use App\Http\Controllers\Controller;
use App\Models\School;
use App\Models\ServiceAgreement;
use App\Models\Student;
use App\Models\User;
use App\Services\Agreements\AgreementContract;
use App\Services\AuditLogger;
use App\Services\PlatformProfile;
use App\Services\Sms\SmsService;
use App\Services\SubscriptionPricingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;

/**
 * The school owner's side of the electronic service agreement: pick a package, read the
 * agreement, sign it with their password, then wait for the platform to accept it.
 *
 * These routes are exempt from the subscription block (see InitializeTenancy), because the
 * moment a school needs them is exactly when its trial has ended.
 */
final class AgreementController extends Controller
{
    public function __construct(private readonly SubscriptionPricingService $pricing) {}

    /** GET /agreement/options — the packages priced for this school, and where its agreement stands. */
    public function options(Request $request): JsonResponse
    {
        $months = $this->months($request);
        $students = $this->studentCount();

        $plans = collect(['basic', 'pro', 'enterprise'])->map(function (string $plan) use ($months, $students) {
            $q = $this->pricing->quote($plan, $months, $students);

            return ['plan' => $plan] + array_intersect_key($q, array_flip(['price_per_student', 'amount_cents', 'currency'])) + ['available' => $q['amount_cents'] !== null];
        })->values();

        return response()->json([
            'school' => ['name' => $this->school()->name],
            'student_count' => $students,
            'months' => $months,
            'months_options' => config('agreements.months'),
            'plans' => $plans,
            'payment_due_days' => PlatformProfile::paymentDueDays(),
            'current' => $this->summary($this->latest()),
        ]);
    }

    /** GET /agreement/preview — the document exactly as it would be signed, with the owner's details filled in. */
    public function preview(Request $request): JsonResponse
    {
        $data = $this->validatedPackage($request);
        $quote = $this->quoteFor($data['plan'], $data['months']);
        if ($quote === null) {
            return response()->json(['message' => __('messages.agreement_package_unavailable')], 422);
        }

        $user = $request->user();

        return response()->json([
            'document' => $this->document($quote, $data['plan'], null, [
                'name' => $user->name, 'role' => __('messages.agreement_owner_role'), 'email' => $user->email,
            ]),
            'quote' => $quote,
        ]);
    }

    /** GET /agreement/current */
    public function current(): JsonResponse
    {
        return response()->json(['current' => $this->summary($this->latest())]);
    }

    /**
     * GET /agreement/signed-document — the agreement with both signatures, for printing or saving as PDF.
     * Refused until the platform has countersigned: before that there is nothing final to print.
     */
    public function signedDocument(): JsonResponse
    {
        $a = ServiceAgreement::where('school_id', $this->school()->id)
            ->whereIn('status', [ServiceAgreement::ACCEPTED, ServiceAgreement::ACTIVE])
            ->whereNotNull('countersigned_at')->orderByDesc('id')->first();

        if (! $a || ! $a->isCountersigned()) {
            return response()->json(['message' => __('messages.agreement_not_countersigned'), 'code' => 'NOT_COUNTERSIGNED'], 409);
        }

        $integrity = $a->integrity();
        $doc = $a->contentDocument();

        return response()->json([
            'document' => $doc,
            'reference' => $a->reference,
            'verified' => $integrity['content'] && $integrity['signature'] && $a->countersignatureValid() === true,
            'signatures' => [
                'client' => [
                    'name' => $a->signer_name, 'role' => $doc['signatory']['role'] ?? null, 'company' => $this->school()->name,
                    'signed_at' => $a->signed_at->toDateTimeString(), 'fingerprint' => substr((string) $a->signature_hash, 0, 16),
                ],
                'provider' => [
                    'name' => $a->countersigner_name, 'company' => PlatformProfile::provider()['name'],
                    'signed_at' => $a->countersigned_at->toDateTimeString(), 'fingerprint' => substr((string) $a->countersign_hash, 0, 16),
                ],
            ],
        ]);
    }

    /** POST /agreement/sign */
    public function sign(Request $request): JsonResponse
    {
        $data = $request->validate([
            'plan' => ['required', Rule::in(['basic', 'pro', 'enterprise'])],
            'months' => ['required', 'integer', Rule::in(config('agreements.months'))],
            'password' => ['required', 'string', 'max:255'],
            'password_confirmation' => ['required', 'same:password'],
            'accept_terms' => ['accepted'],
            'accept_privacy' => ['accepted'],
        ]);

        $user = $request->user();

        // The password is the signature: it must be this person's own, entered twice.
        if (! Hash::check($data['password'], $user->password)) {
            Log::warning('[Agreement] wrong password on signing', ['user_id' => $user->id, 'school_id' => $this->school()->id]);

            return response()->json(['message' => __('messages.agreement_wrong_password'), 'errors' => ['password' => [__('messages.agreement_wrong_password')]]], 422);
        }

        $quote = $this->quoteFor($data['plan'], $data['months']);
        if ($quote === null) {
            return response()->json(['message' => __('messages.agreement_package_unavailable')], 422);
        }
        if ($quote['amount_cents'] <= 0) {
            return response()->json(['message' => __('messages.agreement_no_students')], 422);
        }

        $school = $this->school();
        $signedAt = now();

        $agreement = DB::connection('mysql')->transaction(function () use ($school, $user, $data, $quote, $signedAt, $request) {
            // Serialise per school so a double click can never produce two agreements.
            School::on('mysql')->whereKey($school->id)->lockForUpdate()->first();

            $open = ServiceAgreement::where('school_id', $school->id)->whereIn('status', [ServiceAgreement::SUBMITTED, ServiceAgreement::ACCEPTED])->first();
            if ($open) {
                return $open->status === ServiceAgreement::SUBMITTED ? 'submitted' : 'accepted';
            }

            $agreement = ServiceAgreement::create([
                'school_id' => $school->id,
                'status' => ServiceAgreement::SUBMITTED,
                'plan' => $data['plan'],
                'months' => $data['months'],
                'student_count' => $quote['student_count'],
                'price_per_student_cents' => $quote['price_per_student'],
                'amount_cents' => $quote['amount_cents'],
                'currency' => $quote['currency'],
                'contract_version' => config('agreements.version'),
                'locale' => $this->locale(),
                'content' => '{}', 'content_hash' => str_repeat('0', 64), 'signature_hash' => str_repeat('0', 64),
                'signed_by' => $user->id,
                'signer_name' => $user->name,
                'signer_email' => $user->email,
                'signed_at' => $signedAt,
                'signer_ip' => $request->ip(),
                'signer_user_agent' => mb_substr((string) $request->userAgent(), 0, 255),
            ]);

            $reference = sprintf('NXT-%s-%05d', $signedAt->format('Y'), $agreement->id);
            $document = $this->document($quote, $data['plan'], $reference, [
                'name' => $user->name, 'role' => __('messages.agreement_owner_role'), 'email' => $user->email,
                'signed_at' => $signedAt->toDateTimeString(), 'method' => __('messages.agreement_signed_method'),
            ]);
            $hash = ServiceAgreement::hashContent($document);

            $agreement->forceFill([
                'reference' => $reference,
                'content' => json_encode($document, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'content_hash' => $hash,
                'signature_hash' => ServiceAgreement::sign($hash, (int) $user->id, $signedAt->toIso8601String(), $reference),
            ])->save();

            return $agreement;
        });

        if (is_string($agreement)) {
            $message = $agreement === 'submitted' ? __('messages.agreement_already_submitted') : __('messages.agreement_already_accepted');

            return response()->json(['message' => $message, 'current' => $this->summary($this->latest())], 409);
        }

        try {
            AuditLogger::log('agreement.signed', null, ['reference' => $agreement->reference, 'plan' => $agreement->plan, 'months' => $agreement->months, 'amount_cents' => $agreement->amount_cents]);
        } catch (\Throwable $e) {
            Log::warning('[Agreement] audit log failed: '.$e->getMessage());
        }
        $this->notifyPlatform($agreement, $school);

        return response()->json(['current' => $this->summary($agreement)], 201);
    }

    // ── helpers ─────────────────────────────────────────────────────────────

    private function school(): School
    {
        return request()->attributes->get('tenant_school');
    }

    private function locale(): string
    {
        return app()->getLocale() === 'en' ? 'en' : 'sw';
    }

    private function studentCount(): int
    {
        return Student::count();
    }

    private function latest(): ?ServiceAgreement
    {
        return ServiceAgreement::where('school_id', $this->school()->id)->orderByDesc('id')->first();
    }

    private function months(Request $request): int
    {
        $months = (int) $request->query('months', 12);

        return in_array($months, config('agreements.months'), true) ? $months : 12;
    }

    private function validatedPackage(Request $request): array
    {
        return $request->validate([
            'plan' => ['required', Rule::in(['basic', 'pro', 'enterprise'])],
            'months' => ['required', 'integer', Rule::in(config('agreements.months'))],
        ]);
    }

    /** @return array{student_count: int, price_per_student: int, amount_cents: int, currency: string, months: int}|null */
    private function quoteFor(string $plan, int $months): ?array
    {
        $q = $this->pricing->quote($plan, $months, $this->studentCount());

        return $q['amount_cents'] === null ? null : $q;
    }

    private function document(array $quote, string $plan, ?string $reference, array $signatory): array
    {
        $school = $this->school();

        return AgreementContract::build([
            'school' => $school->only(['name', 'registration_number', 'region', 'district', 'phone', 'email']),
            'plan' => $plan,
            'months' => $quote['months'],
            'students' => $quote['student_count'],
            'rate_cents' => $quote['price_per_student'],
            'amount_cents' => $quote['amount_cents'],
            'currency' => $quote['currency'],
            'date' => now()->toDateString(),
            'reference' => $reference,
            'signatory' => $signatory,
        ], $this->locale());
    }

    private function summary(?ServiceAgreement $a): ?array
    {
        return $a ? [
            'reference' => $a->reference,
            'status' => $a->status,
            'plan' => $a->plan,
            'months' => $a->months,
            'amount_cents' => $a->amount_cents,
            'currency' => $a->currency,
            'signed_at' => $a->signed_at?->toDateTimeString(),
            'reviewed_at' => $a->reviewed_at?->toDateTimeString(),
            'review_note' => $a->status === ServiceAgreement::REJECTED ? $a->review_note : null,
            'countersigned_at' => $a->isCountersigned() ? $a->countersigned_at->toDateTimeString() : null,
            'can_print' => $a->isCountersigned(),
        ] : null;
    }

    /** One short SMS to the platform's superadmins. Signing never fails because an SMS did. */
    private function notifyPlatform(ServiceAgreement $a, School $school): void
    {
        try {
            $phones = User::on('mysql')->whereHas('roles', fn ($q) => $q->where('name', 'superadmin'))
                ->whereNotNull('phone')->pluck('phone')->unique();

            $message = "ShulePay: {$school->name} imetuma mkataba {$a->reference} ({$a->plan}, miezi {$a->months}). Tafadhali ukague.";
            $sms = app(SmsService::class)->platform();
            foreach ($phones as $phone) {
                $sms->send($phone, $message);
            }
        } catch (\Throwable $e) {
            Log::warning('[Agreement] platform SMS failed: '.$e->getMessage());
        }
    }
}
