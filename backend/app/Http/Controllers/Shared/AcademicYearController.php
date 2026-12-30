<?php

namespace App\Http\Controllers\Shared;

use App\Http\Controllers\Controller;
use App\Models\AcademicYear;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class AcademicYearController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $schoolId = $this->schoolIdForQuery($request);

        $years = AcademicYear::with('terms')
            ->when(! $this->isTenantMode() && $schoolId, fn ($q) => $q->where('school_id', $schoolId))
            ->orderByDesc('name')
            ->get();

        return response()->json($years);
    }

    public function show(AcademicYear $academicYear): JsonResponse
    {
        return response()->json($academicYear->load('terms'));
    }

    public function store(Request $request): JsonResponse
    {
        $schoolId = $this->schoolIdForQuery($request);
        $tenantMode = $this->isTenantMode();

        $uniqueRule = $tenantMode
            ? Rule::unique('academic_years')
            : Rule::unique('academic_years')->where('school_id', $schoolId);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:100', $uniqueRule],
            'school_id' => $tenantMode ? 'sometimes|integer' : 'required|integer|exists:schools,id',
            'start_date' => 'required|date',
            'end_date' => 'required|date|after:start_date',
            'is_current' => 'boolean',
        ]);

        $year = DB::transaction(function () use ($data, $tenantMode, $schoolId) {
            if (! empty($data['is_current'])) {
                $q = AcademicYear::query();
                if (! $tenantMode) {
                    $q->where('school_id', $data['school_id'] ?? $schoolId);
                }
                $q->update(['is_current' => false]);
            }

            $createData = [
                'name' => $data['name'],
                'start_date' => $data['start_date'],
                'end_date' => $data['end_date'],
                'is_current' => $data['is_current'] ?? false,
            ];
            if (! $tenantMode) {
                $createData['school_id'] = $data['school_id'] ?? $schoolId;
            }

            return AcademicYear::create($createData);
        });

        return response()->json($year, 201);
    }

    public function update(Request $request, AcademicYear $academicYear): JsonResponse
    {
        $tenantMode = $this->isTenantMode();
        $schoolId = $request->input('school_id') ?? $academicYear->school_id;

        $uniqueRule = $tenantMode
            ? Rule::unique('academic_years')->ignore($academicYear->id)
            : Rule::unique('academic_years')->where('school_id', $schoolId)->ignore($academicYear->id);

        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:100', $uniqueRule],
            'school_id' => 'sometimes|required|integer|exists:schools,id',
            'start_date' => 'sometimes|required|date',
            'end_date' => 'sometimes|required|date|after:start_date',
            'is_current' => 'sometimes|boolean',
        ]);

        DB::transaction(function () use ($data, $academicYear, $tenantMode) {
            if (! empty($data['is_current'])) {
                $q = AcademicYear::where('id', '!=', $academicYear->id);
                if (! $tenantMode) {
                    $schoolId = $data['school_id'] ?? $academicYear->school_id;
                    $q->where('school_id', $schoolId);
                }
                $q->update(['is_current' => false]);
            }

            $academicYear->update($data);
        });

        return response()->json($academicYear->fresh()->load('terms'), 200);
    }

    public function destroy(AcademicYear $academicYear): JsonResponse
    {
        if ($academicYear->terms()->exists()) {
            return response()->json(['message' => __('messages.an_academic_year_with_terms_cannot_be')], 422);
        }
        $academicYear->delete();

        return response()->json(['message' => __('messages.academic_year_deleted')]);
    }
}
