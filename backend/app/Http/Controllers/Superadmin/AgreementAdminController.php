<?php

namespace App\Http\Controllers\Superadmin;

use App\Http\Controllers\Controller;
use App\Models\ServiceAgreement;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\PlatformProfile;
use App\Services\Sms\SmsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;

/** The platform's side: review what a school signed, then accept or reject it. */
final class AgreementAdminController extends Controller
{
    /** GET /superadmin/agreements */
    public function index(Request $request): JsonResponse
    {
        $rows = ServiceAgreement::with('school:id,name,slug')
            ->when($request->query('status'), fn ($q, $s) => $q->where('status', $s))
            ->orderByRaw("FIELD(status, 'submitted', 'accepted', 'active', 'rejected')")
            ->orderByDesc('id')
            ->get()
            ->map(fn (ServiceAgreement $a) => $this->row($a));

        return response()->json(['data' => $rows]);
    }

    /** GET /superadmin/agreements/{agreement} — the signed document and the proof that goes with it. */
    public function show(ServiceAgreement $agreement): JsonResponse
    {
        $agreement->load('school:id,name,slug');

        return response()->json(['data' => $this->row($agreement) + [
            'document' => $agreement->contentDocument(),
            'signature' => [
                'signer_name' => $agreement->signer_name,
                'signer_email' => $agreement->signer_email,
                'signed_at' => $agreement->signed_at->toDateTimeString(),
                'ip' => $agreement->signer_ip,
                'user_agent' => $agreement->signer_user_agent,
                'content_hash' => $agreement->content_hash,
                'signature_hash' => $agreement->signature_hash,
            ],
            'integrity' => $agreement->integrity(),
            'countersignature' => $agreement->countersigned_at ? [
                'name' => $agreement->countersigner_name,
                'signed_at' => $agreement->countersigned_at->toDateTimeString(),
                'ip' => $agreement->countersigner_ip,
                'valid' => $agreement->countersignatureValid(),
            ] : null,
            'review_note' => $agreement->review_note,
        ]]);
    }

    /** POST /superadmin/agreements/{agreement}/accept */
    public function accept(Request $request, ServiceAgreement $agreement): JsonResponse
    {
        // Accepting is the platform's signature: the superadmin confirms with their own password.
        $data = $request->validate([
            'note' => ['nullable', 'string', 'max:500'],
            'password' => ['required', 'string', 'max:255'],
        ]);

        if (! Hash::check($data['password'], $request->user()->password)) {
            Log::warning('[Agreement] wrong password on countersigning', ['user_id' => $request->user()->id, 'agreement' => $agreement->id]);

            return response()->json(['message' => __('messages.agreement_wrong_password'), 'errors' => ['password' => [__('messages.agreement_wrong_password')]]], 422);
        }

        return $this->review($agreement, ServiceAgreement::ACCEPTED, $data['note'] ?? null, 'agreement.accepted', $request);
    }

    /** POST /superadmin/agreements/{agreement}/reject */
    public function reject(Request $request, ServiceAgreement $agreement): JsonResponse
    {
        $data = $request->validate(['note' => ['required', 'string', 'max:500']], ['note.required' => __('messages.agreement_review_note_required')]);

        return $this->review($agreement, ServiceAgreement::REJECTED, $data['note'], 'agreement.rejected');
    }

    private function review(ServiceAgreement $agreement, string $status, ?string $note, string $audit, ?Request $request = null): JsonResponse
    {
        $decided = DB::connection('mysql')->transaction(function () use ($agreement, $status, $note, $request) {
            $locked = ServiceAgreement::lockForUpdate()->find($agreement->id);
            if ($locked->status !== ServiceAgreement::SUBMITTED) {
                return false;
            }

            $fields = ['status' => $status, 'reviewed_by' => auth()->id(), 'reviewed_at' => now(), 'review_note' => $note];
            if ($status === ServiceAgreement::ACCEPTED) {
                $at = now();
                $user = auth()->user();
                $fields += [
                    'countersigned_by' => $user->id, 'countersigner_name' => $user->name, 'countersigned_at' => $at,
                    'countersigner_ip' => $request?->ip(),
                    'countersign_hash' => ServiceAgreement::countersign((string) $locked->signature_hash, $user->id, $at->toIso8601String(), (string) $locked->reference),
                ];
            }
            $locked->forceFill($fields)->save();

            return true;
        });

        if (! $decided) {
            return response()->json(['message' => __('messages.agreement_not_awaiting_review')], 422);
        }
        $agreement = $agreement->fresh();

        AuditLogger::log($audit, $agreement->school, ['reference' => $agreement->reference, 'note' => $note]);
        $this->notifyOwner($agreement, $status);

        return response()->json(['data' => $this->row($agreement->fresh('school:id,name,slug'))]);
    }

    /** A short SMS to the school's owner: accepted (now pay) or rejected (see the reason in the app). */
    private function notifyOwner(ServiceAgreement $a, string $status): void
    {
        try {
            $owner = User::on('mysql')->where('school_id', $a->school_id)->whereNotNull('phone')
                ->whereHas('roles', fn ($q) => $q->where('name', 'admin'))->first();
            if (! $owner) {
                return;
            }

            $amount = number_format($a->amount_cents / 100, 0, '.', ',');
            $message = $status === ServiceAgreement::ACCEPTED
                ? "ShulePay: Mkataba {$a->reference} umekubaliwa. Lipa {$a->currency} {$amount} ndani ya siku ".PlatformProfile::paymentDueDays().' ili huduma iwezeshwe.'
                : "ShulePay: Mkataba {$a->reference} haujakubaliwa. Fungua ShulePay uone sababu na utume tena.";
            app(SmsService::class)->platform()->send($owner->phone, $message);
        } catch (\Throwable $e) {
            Log::warning('[Agreement] owner SMS failed: '.$e->getMessage());
        }
    }

    private function row(ServiceAgreement $a): array
    {
        return [
            'id' => $a->id,
            'reference' => $a->reference,
            'status' => $a->status,
            'school_id' => $a->school_id,
            'school' => $a->school?->name,
            'plan' => $a->plan,
            'months' => $a->months,
            'student_count' => $a->student_count,
            'amount_cents' => $a->amount_cents,
            'currency' => $a->currency,
            'signer_name' => $a->signer_name,
            'signed_at' => $a->signed_at?->toDateTimeString(),
            'reviewed_at' => $a->reviewed_at?->toDateTimeString(),
            'contract_version' => $a->contract_version,
            'countersigned_at' => $a->countersigned_at?->toDateTimeString(),
        ];
    }
}
