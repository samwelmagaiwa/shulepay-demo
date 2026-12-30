<?php

namespace App\Http\Controllers\Superadmin;

use App\Actions\ProvisionSchool;
use App\Http\Controllers\Controller;
use App\Http\Resources\Superadmin\SchoolProvisionResource;
use App\Jobs\ProvisionSchoolJob;
use App\Models\School;
use App\Models\Subscription;
use App\Services\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class SchoolProvisionController extends Controller
{
    /**
     * GET /superadmin/schools/{school}/provision
     *
     * Returns the current provisioning status of a school.
     */
    public function show(School $school): JsonResponse
    {
        $school->load('subscription');

        return response()->json(new SchoolProvisionResource($school));
    }

    /**
     * POST /superadmin/schools/{school}/provision
     *
     * Dispatches an async provisioning job for the given school.
     * Idempotent --" re-dispatching on an already-provisioned school returns 409.
     */
    public function store(Request $request, School $school): JsonResponse
    {
        if ($school->is_provisioned) {
            return response()->json([
                'message' => __('messages.school_is_already_provisioned'),
                'data' => new SchoolProvisionResource($school->load('subscription')),
            ], 409);
        }

        $trialDays = $request->integer('trial_days', 14);

        ProvisionSchoolJob::dispatch($school, $trialDays);

        AuditLogger::log('school.provision_queued', $school, [
            'trial_days' => $trialDays,
            'queued_by' => auth()->id(),
        ]);

        return response()->json([
            'message' => __('messages.provisioning_started_the_school_database_is_being'),
            'data' => new SchoolProvisionResource($school),
        ], 202);
    }

    /**
     * POST /superadmin/schools/{school}/provision/sync
     *
     * Provisions synchronously --" useful for immediate feedback in the UI or CLI.
     * Only available for non-provisioned schools.
     */
    public function storeSync(Request $request, School $school, ProvisionSchool $action): JsonResponse
    {
        if ($school->is_provisioned) {
            return response()->json([
                'message' => __('messages.school_is_already_provisioned'),
                'data' => new SchoolProvisionResource($school->load('subscription')),
            ], 409);
        }

        $trialDays = $request->integer('trial_days', 14);

        try {
            $result = $action->execute($school, $trialDays);
        } catch (\Throwable $e) {
            return response()->json([
                'message' => 'Provisioning failed: '.$e->getMessage(),
            ], 500);
        }

        AuditLogger::log('school.provisioned', $result->school, [
            'database' => $result->database,
            'trial_days' => $trialDays,
            'url' => $result->tenantUrl(),
        ]);

        $response = [
            'message' => __('messages.school_provisioned_successfully'),
            'data' => new SchoolProvisionResource($result->school->load('subscription')),
        ];

        if ($result->ownerCreated && $result->ownerTempPassword) {
            $response['admin'] = [
                'email' => $result->ownerEmail,
                'temp_password' => $result->ownerTempPassword,
                'note' => 'Share these credentials with the school admin. They must change their password on first login.',
            ];
        } elseif ($result->ownerEmail) {
            $response['admin'] = [
                'email' => $result->ownerEmail,
                'note' => 'An owner account already existed for this school.',
            ];
        }

        return response()->json($response, 201);
    }

    /**
     * DELETE /superadmin/schools/{school}/provision
     *
     * Resets provisioning state --" for development and support use only.
     * Does NOT drop the tenant database (data safety).
     */
    public function destroy(School $school): JsonResponse
    {
        $school->update([
            'is_provisioned' => false,
            'database' => null,
        ]);

        Subscription::where('school_id', $school->id)->delete();

        AuditLogger::log('school.provision_reset', $school, [
            'reset_by' => auth()->id(),
        ]);

        return response()->json([
            'message' => 'Provisioning state reset. Tenant database was NOT dropped --" do that manually if needed.',
        ]);
    }
}
