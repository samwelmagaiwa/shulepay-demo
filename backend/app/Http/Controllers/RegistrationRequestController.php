<?php

namespace App\Http\Controllers;

use App\Models\SchoolRegistrationRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Public endpoint — no auth required.
 * Anyone visiting the landing page can submit a school registration request.
 * A superadmin then reviews and provisions the school manually.
 */
final class RegistrationRequestController extends Controller
{
    /**
     * POST /api/register-request
     * Submit a new school registration inquiry.
     */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'school_name' => 'required|string|max:160',
            'school_level' => 'required|in:primary,secondary',
            'contact_name' => 'required|string|max:100',
            'contact_phone' => 'required|string|max:30',
            'contact_email' => 'nullable|email|max:160',
            'contact_role' => 'nullable|string|max:60',
            'region' => 'nullable|string|max:80',
            'district' => 'nullable|string|max:80',
            'address' => 'nullable|string|max:200',
            'registration_number' => 'nullable|string|max:50',
            'approx_students' => 'nullable|integer|min:1|max:100000',
            'preferred_plan' => 'nullable|in:basic,pro,enterprise',
            'notes' => 'nullable|string|max:1000',
        ]);

        $req = SchoolRegistrationRequest::create($data);

        return response()->json([
            'message' => __('messages.registration_request_submitted_successfully_our_team_will'),
            'reference' => 'REQ-'.str_pad($req->id, 5, '0', STR_PAD_LEFT),
        ], 201);
    }
}
