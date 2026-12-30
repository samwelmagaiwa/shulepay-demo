<?php

namespace App\Http\Controllers\Shared;

use App\Http\Controllers\Controller;
use App\Models\Enrollment;
use App\Models\SchoolClass;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class SchoolClassController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = SchoolClass::query();

        if (! $this->isTenantMode()) {
            $schoolId = $this->schoolIdForQuery($request);
            if ($schoolId) {
                $query->where('school_id', $schoolId);
            }
        }

        $classes = $query->orderBy('sort_order')->get();

        return response()->json($classes);
    }

    public function show(SchoolClass $schoolClass): JsonResponse
    {
        return response()->json($schoolClass);
    }

    public function store(Request $request): JsonResponse
    {
        $tenantMode = $this->isTenantMode();

        $data = $request->validate([
            'name' => 'required|string|max:100',
            'stream' => 'nullable|string|max:50',
            // Central mode defaults to the active school when the client does not name one.
            'school_id' => $tenantMode ? 'sometimes|integer' : 'nullable|integer|exists:schools,id',
            'capacity' => 'nullable|integer|min:1',
            'sort_order' => 'nullable|integer',
        ]);

        if (! $tenantMode && empty($data['school_id'])) {
            $data['school_id'] = $this->schoolIdForQuery($request);
        }

        if (! $tenantMode && empty($data['school_id'])) {
            throw ValidationException::withMessages(['school_id' => 'Choose a school first.']);
        }

        $this->assertNameFree($data['name'], $data['stream'] ?? null, $data['school_id'] ?? null);

        $class = SchoolClass::create($data);

        return response()->json($class, 201);
    }

    public function update(Request $request, SchoolClass $schoolClass): JsonResponse
    {
        $data = $request->validate([
            'name' => 'sometimes|required|string|max:100',
            'stream' => 'sometimes|nullable|string|max:50',
            'school_id' => 'sometimes|required|integer|exists:schools,id',
            'capacity' => 'sometimes|nullable|integer|min:1',
            'sort_order' => 'sometimes|nullable|integer',
        ]);

        if (isset($data['name']) || array_key_exists('stream', $data)) {
            $this->assertNameFree(
                $data['name'] ?? $schoolClass->name,
                array_key_exists('stream', $data) ? $data['stream'] : $schoolClass->stream,
                $data['school_id'] ?? $schoolClass->school_id,
                $schoolClass->id,
            );
        }

        $schoolClass->update($data);

        return response()->json($schoolClass, 200);
    }

    /** A school cannot have two classes with the same name and stream. */
    private function assertNameFree(string $name, ?string $stream, ?int $schoolId, ?int $ignoreId = null): void
    {
        $stream = filled($stream) ? mb_strtolower(trim($stream)) : null;

        $taken = SchoolClass::query()
            ->when($schoolId && ! $this->isTenantMode(), fn ($q) => $q->where('school_id', $schoolId))
            ->when($ignoreId, fn ($q) => $q->whereKeyNot($ignoreId))
            ->whereRaw('LOWER(name) = ?', [mb_strtolower(trim($name))])
            ->when(
                $stream,
                fn ($q) => $q->whereRaw('LOWER(stream) = ?', [$stream]),
                fn ($q) => $q->where(fn ($w) => $w->whereNull('stream')->orWhere('stream', '')),
            )
            ->exists();

        if ($taken) {
            throw ValidationException::withMessages(['name' => 'A class with this name and stream already exists.']);
        }
    }

    public function destroy(SchoolClass $schoolClass): JsonResponse
    {
        $hasEnrollments = Enrollment::where('school_class_id', $schoolClass->id)->exists();

        if ($hasEnrollments) {
            return response()->json(['message' => __('messages.cannot_delete_class_with_enrolled_students')], 422);
        }

        $schoolClass->delete();

        return response()->json(null, 204);
    }
}
