<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Attendance;
use App\Models\Enrollment;
use App\Models\SchoolClass;
use App\Models\SchoolNotification;
use App\Models\Student;
use App\Models\Term;
use App\Models\User;
use App\Services\Sms\SmsService;
use App\Services\Sms\SmsTemplates;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class AttendanceController extends Controller
{
    /**
     * Get the attendance register for a class on a given date.
     * Returns all active enrolled students with their attendance status if already marked.
     */
    public function getRegister(Request $request)
    {
        $request->validate([
            'school_class_id' => 'required|exists:school_classes,id',
            'date' => 'nullable|date',
        ]);

        $classId = $request->school_class_id;
        $date = $request->date ?? now()->toDateString();

        $class = SchoolClass::findOrFail($classId);

        // Get active enrollments for this class
        $enrollments = Enrollment::where('school_class_id', $classId)
            ->where('status', 'active')
            ->with('student')
            ->get();

        // Get existing attendance records for this date
        $existing = Attendance::where('school_class_id', $classId)
            ->where('date', $date)
            ->get()
            ->keyBy('student_id');

        $students = $enrollments->map(function ($enrollment) use ($existing) {
            $student = $enrollment->student;
            if (! $student) {
                return null; // skip orphaned enrollment (student record deleted)
            }
            $attendance = $existing->get($student->id);

            return [
                'student_id' => $student->id,
                'full_name' => $student->fullName(),
                'admission_number' => $enrollment->admission_number,
                'status' => $attendance?->status ?? null,
                'remarks' => $attendance?->remarks ?? null,
                'attendance_id' => $attendance?->id ?? null,
            ];
        })->filter()->sortBy('full_name')->values();

        return response()->json([
            'class' => ['id' => $class->id, 'name' => $class->name],
            'date' => $date,
            // a register already taken for this class and day: the screen says so and asks before it is changed
            'submitted' => $existing->isNotEmpty(),
            'submitted_at' => $existing->max('updated_at')?->toIso8601String(),
            'students' => $students,
        ]);
    }

    /**
     * Bulk mark/update attendance for a class on a date.
     */
    public function bulkMark(Request $request)
    {
        $request->validate([
            'school_class_id' => 'required|exists:school_classes,id',
            'date' => 'required|date',
            'records' => 'required|array|min:1',
            'records.*.student_id' => 'required|exists:students,id',
            'records.*.status' => 'required|in:present,absent,late',
            'records.*.remarks' => 'nullable|string',
        ]);

        $classId = $request->school_class_id;
        $date = $request->date;
        $records = $request->records;
        $saved = [];

        // What was recorded before: sending the same register again must not alert the parents a second time.
        $before = Attendance::where('school_class_id', $classId)->where('date', $date)->pluck('status', 'student_id');

        DB::transaction(function () use ($records, $classId, $date, &$saved) {
            foreach ($records as $rec) {
                $att = Attendance::updateOrCreate(
                    ['date' => $date, 'student_id' => $rec['student_id'], 'school_class_id' => $classId],
                    [
                        'status' => $rec['status'],
                        'remarks' => $rec['remarks'] ?? null,
                    ]
                );
                $saved[] = $att;
            }
        });

        // Notify owners about absent students (in-app + SMS)
        // Only pupils who are newly absent are announced (a re-submitted register changes nothing for the others).
        $absentRecords = collect($records)->where('status', 'absent')
            ->filter(fn ($r) => ($before[$r['student_id']] ?? null) !== 'absent')->values();
        if ($absentRecords->count() > 0) {
            $class = SchoolClass::find($classId);
            $className = $class?->name ?? 'Darasa';

            $absentStudents = $absentRecords->map(function ($r) {
                $student = Student::with(['currentEnrollment', 'guardians'])->find($r['student_id']);

                return $student ? [
                    'id' => $student->id,
                    'name' => $student->fullName(),
                    'admission_number' => $student->currentEnrollment?->admission_number,
                    'guardian_phones' => $student->guardians
                        ->filter(fn ($g) => $g->pivot->receives_sms && $g->phone)
                        ->pluck('phone')
                        ->values()
                        ->toArray(),
                ] : null;
            })->filter()->values();

            $absentNames = $absentStudents->pluck('name')->join(', ');

            // In-app notification
            $activeSchoolId = app()->bound('active_school') ? app('active_school')->id : null;
            SchoolNotification::create([
                'school_id' => $activeSchoolId,
                'type' => 'absence_alert',
                'title' => "Wanafunzi {$absentRecords->count()} hawakuhudhuria - {$className}",
                'body' => "Tarehe {$date}: {$absentNames}",
                'data' => [
                    'class_id' => $classId,
                    'date' => $date,
                    'absent_count' => $absentRecords->count(),
                ],
                'recipient_role' => 'admin',
                'is_read' => false,
            ]);

            try {
                $sms = app(SmsService::class);

                // SMS to school owner(s)
                $ownerPhones = User::whereHas('roles', fn ($q) => $q->where('name', 'admin'))
                    ->whereNotNull('phone')
                    ->pluck('phone')
                    ->unique()
                    ->values()
                    ->toArray();

                foreach ($absentStudents as $student) {
                    $message = SmsTemplates::absenceAlert(
                        $student['name'],
                        $className,
                        $date,
                        $student['admission_number']
                    );

                    // Notify school owners
                    if (! empty($ownerPhones)) {
                        $sms->sendBulk($ownerPhones, $message);
                    }

                    // Notify guardians who opted in — skip any phone already notified as owner
                    $guardianOnly = array_values(array_diff($student['guardian_phones'], $ownerPhones));
                    if (! empty($guardianOnly)) {
                        $guardianMsg = SmsTemplates::absenceAlertGuardian(
                            $student['name'],
                            $className,
                            $date,
                            $student['admission_number']
                        );
                        $sms->sendBulk($guardianOnly, $guardianMsg);
                    }
                }
            } catch (\Throwable $e) {
                Log::warning('[AttendanceController] absence SMS failed: '.$e->getMessage());
            }
        }

        return response()->json([
            'saved' => count($saved),
            'absent_count' => collect($records)->where('status', 'absent')->count(),
            'newly_absent' => $absentRecords->count(),
            'late_count' => collect($records)->where('status', 'late')->count(),
            'updated' => $before->isNotEmpty(),
        ]);
    }

    /**
     * Attendance summary for a date or date range (per class).
     * Accepts either `date` (single day) or `from_date`+`to_date` (range).
     */
    public function summary(Request $request)
    {
        $request->validate([
            'date' => 'nullable|date',
            'from_date' => 'nullable|date',
            'to_date' => 'nullable|date|after_or_equal:from_date',
        ]);

        // Support both single-date and range params
        $fromDate = $request->from_date ?? $request->date ?? now()->toDateString();
        $toDate = $request->to_date ?? $request->date ?? now()->toDateString();

        $summary = Attendance::whereBetween('date', [$fromDate, $toDate])
            ->select('school_class_id', 'status', DB::raw('count(*) as count'))
            ->groupBy('school_class_id', 'status')
            ->with('schoolClass:id,name')
            ->get()
            ->groupBy('school_class_id')
            ->map(function ($group) {
                $byStatus = $group->keyBy('status');

                return [
                    'class_id' => $group->first()->school_class_id,
                    'class_name' => $group->first()->schoolClass?->name,
                    'present' => (int) ($byStatus->get('present')?->count ?? 0),
                    'absent' => (int) ($byStatus->get('absent')?->count ?? 0),
                    'late' => (int) ($byStatus->get('late')?->count ?? 0),
                ];
            })
            ->values();

        return response()->json($summary);
    }

    /**
     * Detailed attendance report for a specific student.
     */
    public function studentReport(Request $request)
    {
        $request->validate([
            'student_id' => 'required|exists:students,id',
            'from_date' => 'required|date',
            'to_date' => 'required|date|after_or_equal:from_date',
        ]);

        $records = Attendance::where('student_id', $request->student_id)
            ->whereBetween('date', [$request->from_date, $request->to_date])
            ->orderBy('date')
            ->get();

        $student = Student::findOrFail($request->student_id);

        return response()->json([
            'student' => ['id' => $student->id, 'name' => $student->fullName()],
            'from_date' => $request->from_date,
            'to_date' => $request->to_date,
            'total_days' => $records->count(),
            'present' => $records->where('status', 'present')->count(),
            'absent' => $records->where('status', 'absent')->count(),
            'late' => $records->where('status', 'late')->count(),
            'records' => $records,
        ]);
    }

    /**
     * Attendance percentage per student for a term (or explicit date range).
     * Used by report cards and the Reports page.
     *
     * GET /api/attendance/term-percentage
     *   ?term_id=1                          — use the term's date range
     *   ?from_date=YYYY-MM-DD&to_date=...   — explicit range (overrides term_id)
     *   ?school_class_id=5                  — optional: filter to one class
     *   ?student_id=12                      — optional: single student
     */
    public function termPercentage(Request $request)
    {
        $request->validate([
            'term_id' => 'nullable|exists:terms,id',
            'from_date' => 'nullable|date',
            'to_date' => 'nullable|date|after_or_equal:from_date',
            'school_class_id' => 'nullable|exists:school_classes,id',
            'student_id' => 'nullable|exists:students,id',
        ]);

        // Resolve date range: explicit params win over term dates
        if ($request->filled('from_date') && $request->filled('to_date')) {
            $from = $request->from_date;
            $to = $request->to_date;
            $term = null;
        } else {
            $term = $request->term_id
                ? Term::findOrFail($request->term_id)
                : Term::where('is_current', true)->first();

            if (! $term) {
                return response()->json(['message' => __('messages.no_term_found_pass_term_id_or')], 422);
            }
            $from = $term->start_date->toDateString();
            $to = $term->end_date->toDateString();
        }

        // Build attendance query scoped to the date range
        $query = Attendance::whereBetween('date', [$from, $to]);

        if ($request->filled('school_class_id')) {
            $query->where('school_class_id', $request->school_class_id);
        }
        if ($request->filled('student_id')) {
            $query->where('student_id', $request->student_id);
        }

        $rows = $query->select('student_id', 'status', DB::raw('count(*) as cnt'))
            ->groupBy('student_id', 'status')
            ->get()
            ->groupBy('student_id');

        // Count distinct school days marked for any student in this period/class
        $schoolDaysQuery = Attendance::whereBetween('date', [$from, $to]);
        if ($request->filled('school_class_id')) {
            $schoolDaysQuery->where('school_class_id', $request->school_class_id);
        }
        $totalSchoolDays = $schoolDaysQuery->distinct('date')->count('date');

        $results = $rows->map(function ($group, $studentId) use ($totalSchoolDays) {
            $byStatus = $group->keyBy('status');
            $present = (int) ($byStatus->get('present')?->cnt ?? 0);
            $late = (int) ($byStatus->get('late')?->cnt ?? 0);
            $absent = (int) ($byStatus->get('absent')?->cnt ?? 0);
            $attended = $present + $late; // late counts as attended
            $days = max($totalSchoolDays, $present + $late + $absent);
            $pct = $days > 0 ? round(($attended / $days) * 100, 1) : null;

            $student = Student::find($studentId);

            return [
                'student_id' => $studentId,
                'student_name' => $student?->fullName(),
                'present' => $present,
                'late' => $late,
                'absent' => $absent,
                'total_days' => $days,
                'percentage' => $pct,
            ];
        })->values();

        return response()->json([
            'from_date' => $from,
            'to_date' => $to,
            'term' => $term ? ['id' => $term->id, 'name' => $term->name] : null,
            'total_school_days' => $totalSchoolDays,
            'students' => $results,
        ]);
    }
}
