<?php

namespace App\Http\Controllers\Superadmin;

use App\Actions\ProvisionSchool;
use App\Http\Controllers\Controller;
use App\Mail\SchoolAdminCredentials;
use App\Models\School;
use App\Models\SchoolRegistrationRequest;
use App\Services\AuditLogger;
use App\Services\Sms\SmsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/**
 * Superadmin management of school registration requests.
 */
final class RegistrationRequestAdminController extends Controller
{
    /**
     * GET /superadmin/registration-requests
     */
    public function index(Request $request): JsonResponse
    {
        $query = SchoolRegistrationRequest::with(['reviewer:id,name', 'school:id,name,slug'])
            ->orderByRaw("FIELD(status,'pending','approved','rejected')")
            ->orderByDesc('created_at');

        if ($status = $request->query('status')) {
            $query->where('status', $status);
        }

        if ($search = $request->query('search')) {
            $query->where(function ($q) use ($search) {
                $q->where('school_name', 'like', "%{$search}%")
                    ->orWhere('contact_name', 'like', "%{$search}%")
                    ->orWhere('contact_phone', 'like', "%{$search}%");
            });
        }

        return response()->json(['data' => $query->get()->map(fn ($r) => $this->format($r))]);
    }

    /**
     * POST /superadmin/registration-requests/{request}/approve
     * Mark as approved (superadmin will then provision manually).
     */
    public function approve(Request $request, SchoolRegistrationRequest $registrationRequest): JsonResponse
    {
        $data = $request->validate(['review_notes' => 'nullable|string|max:500']);

        $registrationRequest->update([
            'status' => 'approved',
            'reviewed_by' => auth()->id(),
            'reviewed_at' => now(),
            'review_notes' => $data['review_notes'] ?? null,
        ]);

        return response()->json(['data' => $this->format($registrationRequest->fresh(['reviewer', 'school']))]);
    }

    /**
     * POST /superadmin/registration-requests/{request}/reject
     */
    public function reject(Request $request, SchoolRegistrationRequest $registrationRequest): JsonResponse
    {
        $data = $request->validate(['review_notes' => 'nullable|string|max:500']);

        $registrationRequest->update([
            'status' => 'rejected',
            'reviewed_by' => auth()->id(),
            'reviewed_at' => now(),
            'review_notes' => $data['review_notes'] ?? null,
        ]);

        return response()->json(['data' => $this->format($registrationRequest->fresh(['reviewer', 'school']))]);
    }

    /**
     * POST /superadmin/registration-requests/{request}/confirm-payment
     * Mark payment as received for an approved request.
     */
    public function confirmPayment(Request $request, SchoolRegistrationRequest $registrationRequest): JsonResponse
    {
        if ($registrationRequest->status !== 'approved') {
            return response()->json(['message' => __('messages.request_must_be_approved_before_confirming_payment')], 422);
        }

        $data = $request->validate([
            'payment_method' => 'required|string|max:60',
            'payment_reference' => 'nullable|string|max:100',
            'payment_amount_cents' => 'nullable|integer|min:1',
        ]);

        $registrationRequest->update([
            'payment_status' => 'paid',
            'payment_confirmed_at' => now(),
            'payment_confirmed_by' => auth()->id(),
            'payment_method' => $data['payment_method'],
            'payment_reference' => $data['payment_reference'] ?? null,
            'payment_amount_cents' => $data['payment_amount_cents'] ?? null,
        ]);

        return response()->json(['data' => $this->format($registrationRequest->fresh(['reviewer', 'school']))]);
    }

    /**
     * POST /superadmin/registration-requests/{request}/provision
     *
     * Creates the school record and provisions its tenant database in one step.
     * The request must be approved first. Links school_id back to the request.
     */
    public function provision(Request $request, SchoolRegistrationRequest $registrationRequest, ProvisionSchool $action, SmsService $sms): JsonResponse
    {
        if ($registrationRequest->status !== 'approved') {
            return response()->json(['message' => __('messages.request_must_be_approved_before_provisioning')], 422);
        }

        if ($registrationRequest->school_id) {
            return response()->json(['message' => __('messages.school_already_provisioned_for_this_request')], 409);
        }

        $data = $request->validate([
            'provision_type' => 'required|in:trial,paid',
            'name' => 'required|string|max:150',
            'code' => 'required|string|max:10|alpha_num|uppercase|unique:mysql.schools,code',
            'level' => 'required|in:primary,secondary',
            'registration_number' => 'nullable|string|max:50',
            'owner_name' => 'nullable|string|max:100',
            'phone' => 'nullable|string|max:20',
            'email' => 'nullable|email|max:100',
            'region' => 'nullable|string|max:100',
            'district' => 'nullable|string|max:100',
            'address' => 'nullable|string|max:255',
            // trial fields
            'trial_plan' => 'required_if:provision_type,trial|nullable|in:basic,pro,enterprise',
            'trial_days' => 'required_if:provision_type,trial|nullable|integer|min:1|max:365',
        ]);

        if ($data['provision_type'] === 'paid' && $registrationRequest->payment_status !== 'paid') {
            return response()->json(['message' => __('messages.payment_must_be_confirmed_before_provisioning_with')], 422);
        }

        // Auto-generate unique slug
        $base = Str::slug($data['name']);
        $slug = $base;
        $n = 1;
        while (School::where('slug', $slug)->exists()) {
            $slug = $base.'-'.$n++;
        }
        $data['slug'] = $slug;

        $provisionType = $data['provision_type'];
        $trialDays = (int) ($data['trial_days'] ?? 14);
        $trialPlan = $data['trial_plan'] ?? 'basic';

        unset($data['provision_type'], $data['trial_days'], $data['trial_plan']);

        $school = School::create(array_merge($data, ['is_active' => true]));

        try {
            $result = $action->execute($school, $trialDays, $provisionType === 'trial' ? $trialPlan : null);
        } catch (\Throwable $e) {
            $school->delete();

            return response()->json(['message' => 'Provisioning failed: '.$e->getMessage()], 500);
        }

        // Link request → school
        $registrationRequest->update(['school_id' => $school->id]);

        AuditLogger::log('school.provisioned_from_request', $result->school, [
            'request_id' => $registrationRequest->id,
            'provision_type' => $provisionType,
            'database' => $result->database,
            'trial_days' => $trialDays,
            'trial_plan' => $provisionType === 'trial' ? $trialPlan : null,
        ]);

        // Always notify the director — even if the account already existed
        $smsSent = false;
        $emailSent = false;
        $appUrl = rtrim(config('app.url'), '/');

        // SMS — include password only for new accounts
        $phone = $registrationRequest->contact_phone;
        if ($phone) {
            $smsText = $result->ownerTempPassword
                ? "ShulePay: Akaunti ya {$school->name} imeundwa.\n".
                  "Barua pepe: {$result->ownerEmail}\n".
                  "Neno la siri: {$result->ownerTempPassword}\n".
                  "Ingia: {$appUrl}\n".
                  'Badilisha neno la siri baada ya kuingia.'
                : "ShulePay: Shule yako '{$school->name}' imewezeshwa.\n".
                  "Ingia kwa: {$result->ownerEmail}\n".
                  "Tovuti: {$appUrl}";

            try {
                // ShulePay's own message to the director: always the platform account, and
                // reported as sent only if the gateway actually accepted it.
                $smsSent = $sms->platform()->send($phone, $smsText);
            } catch (\Throwable $e) {
                Log::warning("[Provision] SMS to director failed: {$e->getMessage()}");
            }
        }

        // Email — always send
        $contactEmail = $registrationRequest->contact_email;
        if ($contactEmail) {
            try {
                Mail::to($contactEmail)->send(new SchoolAdminCredentials(
                    schoolName: $school->name,
                    adminEmail: $result->ownerEmail,
                    tempPassword: $result->ownerTempPassword,
                    loginUrl: $appUrl,
                ));
                $emailSent = true;
            } catch (\Throwable $e) {
                Log::warning("[Provision] Email to director failed: {$e->getMessage()}");
            }
        }

        $response = [
            'message' => __('messages.school_created_and_provisioned_successfully'),
            'school' => ['id' => $school->id, 'name' => $school->name, 'slug' => $school->slug],
        ];

        // Always return admin email; temp_password is null for pre-existing accounts
        $delivered = array_filter(['SMS' => $smsSent, 'Email' => $emailSent]);
        $channels = implode(' & ', array_keys($delivered));

        $response['admin'] = [
            'email' => $result->ownerEmail,
            'temp_password' => $result->ownerTempPassword,
            'is_new_account' => $result->ownerCreated,
            'sms_sent' => $smsSent,
            'email_sent' => $emailSent,
            'note' => $result->ownerCreated
                ? ($channels
                    ? "Credentials sent via {$channels}. Director must change password on first login."
                    : 'No phone/email on file — share these credentials manually. Director must change password on first login.')
                : 'Account already existed — share the existing login email with the director.',
        ];

        return response()->json($response, 201);
    }

    private function format(SchoolRegistrationRequest $r): array
    {
        return [
            'id' => $r->id,
            'reference' => 'REQ-'.str_pad($r->id, 5, '0', STR_PAD_LEFT),
            'school_name' => $r->school_name,
            'school_level' => $r->school_level,
            'contact_name' => $r->contact_name,
            'contact_phone' => $r->contact_phone,
            'contact_email' => $r->contact_email,
            'contact_role' => $r->contact_role,
            'region' => $r->region,
            'district' => $r->district,
            'address' => $r->address,
            'registration_number' => $r->registration_number,
            'approx_students' => $r->approx_students,
            'preferred_plan' => $r->preferred_plan,
            'notes' => $r->notes,
            'status' => $r->status,
            'payment_status' => $r->payment_status ?? 'unpaid',
            'payment_method' => $r->payment_method,
            'payment_reference' => $r->payment_reference,
            'payment_amount_cents' => $r->payment_amount_cents,
            'payment_confirmed_at' => $r->payment_confirmed_at?->toDateTimeString(),
            'reviewer' => $r->reviewer?->name,
            'review_notes' => $r->review_notes,
            'reviewed_at' => $r->reviewed_at?->toDateTimeString(),
            'school' => $r->school ? ['id' => $r->school->id, 'name' => $r->school->name] : null,
            'created_at' => $r->created_at->toDateTimeString(),
        ];
    }
}
