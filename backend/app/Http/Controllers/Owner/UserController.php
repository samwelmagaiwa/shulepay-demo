<?php

namespace App\Http\Controllers\Owner;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Http\Middleware\PlanGate;
use App\Mail\UserAccountCreated;
use App\Models\School;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Exam\ExamScope;
use App\Services\Exam\TeacherAssignmentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;

class UserController extends Controller
{
    // Roles any school level can use
    private const ROLES_ALL = ['accountant', 'teacher'];

    // Owner role --" only superadmin may assign this
    private const ROLES_SUPERADMIN_ONLY = ['admin'];

    // Roles restricted to primary schools only
    private const ROLES_PRIMARY = ['teacher_pri', 'academic_pri', 'head_teacher'];

    // Roles restricted to secondary schools only
    private const ROLES_SECONDARY = ['teacher_sec', 'academic_sec', 'headmaster'];

    public function __construct(private readonly TeacherAssignmentService $assignments) {}

    private function allAllowedRoles(): array
    {
        $roles = array_merge(self::ROLES_ALL, self::ROLES_PRIMARY, self::ROLES_SECONDARY);

        // Superadmin can also assign/view the owner role
        if (auth()->user()?->hasRole('superadmin')) {
            $roles = array_merge(self::ROLES_SUPERADMIN_ONLY, $roles);
        }

        return $roles;
    }

    /** Roles the current auth user may assign to others. */
    private function assignableRoles(): array
    {
        // Owner can assign all roles EXCEPT owner itself (only superadmin can do that)
        $roles = array_merge(self::ROLES_ALL, self::ROLES_PRIMARY, self::ROLES_SECONDARY);

        if (auth()->user()?->hasRole('superadmin')) {
            $roles = array_merge(self::ROLES_SUPERADMIN_ONLY, $roles);
        }

        return $roles;
    }

    private function validateRoleForSchool(string $role, ?int $schoolId): void
    {
        $school = School::find($schoolId);
        $level = $school?->level?->value;

        if (in_array($role, self::ROLES_PRIMARY) && $level !== 'primary') {
            throw ValidationException::withMessages([
                'role' => "Role '$role' is only allowed for primary schools.",
            ]);
        }

        if (in_array($role, self::ROLES_SECONDARY) && $level !== 'secondary') {
            throw ValidationException::withMessages([
                'role' => "Role '$role' is only allowed for secondary schools.",
            ]);
        }
    }

    /** @return array<string, array<int, string>> */
    private function assignmentRules(): array
    {
        return [
            'assignments' => ['sometimes', 'array', 'max:500'],
            'assignments.*.school_class_id' => ['required', 'integer'],
            'assignments.*.subject_id' => ['required', 'integer'],
        ];
    }

    /**
     * The classes and subjects to store for someone in $role, validated. A teacher must be
     * given at least one as soon as the school has subjects to give.
     *
     * Null means there is nothing to store: not a teaching role, or the school's plan has no
     * academic module.
     */
    private function teachingPairs(string $role, ?array $given): ?Collection
    {
        if (! in_array($role, UserRole::classroomRoles(), true)) {
            return null;
        }

        $school = app()->bound('active_school') ? app('active_school') : null;
        if ($school && ! auth()->user()?->hasRole('superadmin') && PlanGate::refusedPlan($school, 'pro') !== null) {
            if ($given) {
                throw ValidationException::withMessages(['assignments' => __('messages.your_current_plan_does_not_include_this')]);
            }

            return null;
        }

        $pairs = $this->assignments->validPairs($given ?? []);
        if ($pairs->isEmpty() && $this->assignments->hasAssignableSubjects()) {
            throw ValidationException::withMessages(['assignments' => __('messages.teacher_needs_assignment')]);
        }

        return $pairs;
    }

    /**
     * GET /users/roles?school_id=X
     * Returns assignable roles filtered by school level and caller's own role.
     */
    public function roles(Request $request): JsonResponse
    {
        $schoolId = $request->integer('school_id', 0);
        $school = $schoolId
            ? School::find($schoolId)
            : (app()->bound('active_school') ? app('active_school') : null);
        $level = $school?->level?->value ?? 'primary';

        $isSuperadmin = auth()->user()?->hasRole('superadmin');

        $all = [
            ['value' => 'admin',        'label' => 'School Admin / Director',        'levels' => ['primary', 'secondary'], 'superadmin_only' => true],
            ['value' => 'accountant',   'label' => 'Accountant',                     'levels' => ['primary', 'secondary'], 'superadmin_only' => false],
            ['value' => 'head_teacher', 'label' => 'Head Teacher',                   'levels' => ['primary'],              'superadmin_only' => false],
            ['value' => 'headmaster',   'label' => 'Headmaster / Headmistress',      'levels' => ['secondary'],            'superadmin_only' => false],
            ['value' => 'academic_pri', 'label' => 'Academic Coordinator (Primary)', 'levels' => ['primary'],              'superadmin_only' => false],
            ['value' => 'academic_sec', 'label' => 'Academic Coordinator (Sec)',     'levels' => ['secondary'],            'superadmin_only' => false],
            ['value' => 'teacher_pri',  'label' => 'Class Teacher (Primary)',        'levels' => ['primary'],              'superadmin_only' => false],
            ['value' => 'teacher_sec',  'label' => 'Class Teacher (Secondary)',      'levels' => ['secondary'],            'superadmin_only' => false],
            ['value' => 'teacher',      'label' => 'Teacher',                        'levels' => ['primary', 'secondary'], 'superadmin_only' => false],
        ];

        $roles = collect($all)
            ->filter(fn ($r) => in_array($level, $r['levels']))
            ->filter(fn ($r) => ! $r['superadmin_only'] || $isSuperadmin)
            ->map(fn ($r) => ['value' => $r['value'], 'label' => $r['label']])
            ->values();

        return response()->json($roles);
    }

    public function index(Request $request): JsonResponse
    {
        // Tenant context: all users in this DB belong to this school — no school_id filter needed.
        // Exclude guardian placeholder emails regardless of any erroneously assigned role.
        $users = User::with(['roles', 'teachingAssignments.schoolClass', 'teachingAssignments.subject'])
            ->whereHas('roles', fn ($q) => $q->whereIn('name', $this->allAllowedRoles()))
            ->where('email', 'not like', '%@guardian.local')
            ->where('email', 'not like', '%@guardian.com')
            ->orderBy('name')
            ->paginate(100)
            ->through(fn (User $user) => $this->present($user));

        // Multi-school access belongs to central accounts only (see UserSchoolAccessController).
        return response()->json($users->toArray() + [
            'can_manage_school_access' => $request->user()->getConnectionName() === config('database.default_central', 'mysql'),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|email|unique:users,email',
            'phone' => 'nullable|string|max:20',
            'role' => 'required|string|in:'.implode(',', $this->assignableRoles()),
        ] + $this->assignmentRules());

        $activeSchool = app()->bound('active_school') ? app('active_school') : null;
        $this->validateRoleForSchool($data['role'], $activeSchool?->id);
        $pairs = $this->teachingPairs($data['role'], $data['assignments'] ?? null);

        $tempPassword = 'SHULEPAY';

        // Account, role and classes together: never a teacher left half set up.
        $user = DB::transaction(function () use ($data, $tempPassword, $pairs) {
            $user = User::create([
                'name' => $data['name'],
                'email' => $data['email'],
                'password' => Hash::make($tempPassword),
                'must_change_password' => true,
                'phone' => $data['phone'] ?? null,
            ]);
            $user->syncRoles([$data['role']]);
            if ($pairs !== null) {
                $this->assignments->replace($user, $pairs);
            }

            return $user;
        });

        AuditLogger::log('user_created', $user, [
            'after' => ['name' => $user->name, 'email' => $user->email, 'role' => $data['role'], 'classes' => $pairs?->count() ?? 0],
        ]);

        // Send login credentials to the user's email
        try {
            $roleLabels = [
                'accountant' => 'Accountant',
                'head_teacher' => 'Head Teacher',
                'headmaster' => 'Headmaster / Headmistress',
                'academic_pri' => 'Academic Coordinator',
                'academic_sec' => 'Academic Coordinator',
                'teacher_pri' => 'Class Teacher',
                'teacher_sec' => 'Class Teacher',
                'teacher' => 'Teacher',
            ];

            Mail::to($user->email)->send(new UserAccountCreated(
                userName: $user->name,
                schoolName: $activeSchool?->name ?? config('app.name'),
                role: $roleLabels[$data['role']] ?? ucfirst($data['role']),
                userEmail: $user->email,
                tempPassword: $tempPassword,
                loginUrl: rtrim(config('app.url'), '/'),
            ));
        } catch (\Throwable $e) {
            Log::warning("[UserController] Credentials email failed for {$user->email}: {$e->getMessage()}");
        }

        return response()->json($this->present($user->load(['roles', 'teachingAssignments.schoolClass', 'teachingAssignments.subject'])), 201);
    }

    public function update(Request $request, User $user): JsonResponse
    {
        // Route model binding resolves before InitializeTenancy — re-fetch from the
        // now-correct (tenant) connection using the ID that came in through the URL.
        $user = User::findOrFail($user->getKey());

        $data = $request->validate([
            'name' => 'sometimes|required|string|max:255',
            'email' => 'sometimes|required|email|unique:users,email,'.$user->id,
            'password' => 'sometimes|required|string|min:8',
            'phone' => 'nullable|string|max:20',
            'role' => 'sometimes|required|string|in:'.implode(',', $this->assignableRoles()),
        ] + $this->assignmentRules());

        // Everything is checked before anything is written.
        $role = $data['role'] ?? $user->roles->first()?->name;
        $roleChanges = isset($data['role']) && ! $user->hasRole($data['role']);
        if (isset($data['role'])) {
            $activeSchool = app()->bound('active_school') ? app('active_school') : null;
            $this->validateRoleForSchool($data['role'], $activeSchool?->id);
        }
        $pairs = null;
        if ($role && (array_key_exists('assignments', $data) || $roleChanges)) {
            $pairs = $this->teachingPairs($role, $data['assignments']
                ?? $user->teachingAssignments()->get(['school_class_id', 'subject_id'])->toArray());
        }
        // Somebody who stops teaching keeps no classes behind.
        $stopsTeaching = $roleChanges && ! in_array($role, UserRole::classroomRoles(), true);

        $before = $user->only(['name', 'email']);

        $user->fill(array_filter([
            'name' => $data['name'] ?? null,
            'email' => $data['email'] ?? null,
            'phone' => $data['phone'] ?? null,
        ], fn ($v) => $v !== null));

        if (isset($data['password'])) {
            $user->password = Hash::make($data['password']);
            $user->must_change_password = true;
        }

        DB::transaction(function () use ($user, $data, $pairs, $stopsTeaching) {
            $user->save();
            if (isset($data['role'])) {
                $user->syncRoles([$data['role']]);
            }
            if ($pairs !== null) {
                $this->assignments->replace($user, $pairs);
            } elseif ($stopsTeaching) {
                $user->teachingAssignments()->delete();
            }
        });

        AuditLogger::log('user_updated', $user, [
            'before' => $before,
            'after' => $user->fresh()->only(['name', 'email']),
        ]);

        return response()->json($this->present($user->load(['roles', 'teachingAssignments.schoolClass', 'teachingAssignments.subject'])), 200);
    }

    /** A staff member with their classes and subjects in a flat, labelled list. */
    private function present(User $user): array
    {
        return $user->makeHidden('teachingAssignments')->toArray() + [
            'teaching' => $user->teachingAssignments
                ->filter(fn ($a) => $a->schoolClass && $a->subject)
                ->map(fn ($a) => [
                    'school_class_id' => $a->school_class_id,
                    'subject_id' => $a->subject_id,
                    'class' => ExamScope::classLabel($a->schoolClass),
                    'subject' => $a->subject->name,
                ])
                ->values()
                ->all(),
        ];
    }

    public function destroy(User $user): JsonResponse
    {
        // Route model binding resolves before InitializeTenancy — re-fetch from the
        // now-correct (tenant) connection using the ID that came in through the URL.
        $user = User::findOrFail($user->getKey());

        $authEmail = auth()->user()?->email;
        if ($authEmail && $authEmail === $user->email) {
            return response()->json(['message' => __('messages.cannot_delete_your_own_account')], 422);
        }

        AuditLogger::log('user_deleted', $user, [
            'before' => $user->only(['name', 'email']),
        ]);

        $user->delete();

        return response()->json(null, 204);
    }
}
