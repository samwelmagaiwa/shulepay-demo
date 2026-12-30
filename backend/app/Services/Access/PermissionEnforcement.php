<?php

namespace App\Services\Access;

use App\Http\Controllers\Superadmin\RolePermissionController;
use App\Support\Tenant;
use Illuminate\Http\Request;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Makes the permission ticks on the access screen real for the main modules.
 *
 * Off by default per school (School::settings['access']['enforce']). While off nothing changes: the
 * route's role check is the only gate. When the owner switches it on, a request must additionally be
 * covered by the permission its route maps to (students.view, expenses.create, ...). The role check
 * stays in place, so enforcement can only ever narrow access, never widen it.
 *
 * Fails open: a route with no mapping, or one whose permission is not in the vocabulary, is let through.
 * The owner and superadmin are never restricted.
 */
final class PermissionEnforcement
{
    /** First URI segment => permission module. */
    private const MODULES = [
        'students' => 'students', 'student-drafts' => 'students', 'bulk-import' => 'students',
        'guardians' => 'guardians',
        'invoices' => 'invoices', 'receipts' => 'invoices',
        'payments' => 'payments', 'payment-promises' => 'payments',
        'installments' => 'installments',
        'refunds' => 'refunds',
        'fee-structures' => 'fee_structures', 'primary-fee-categories' => 'fee_structures',
        'discounts' => 'discounts',
        'clearance' => 'clearance',
        'expenses' => 'expenses', 'expense-categories' => 'expenses',
        'petty-cash' => 'petty_cash',
        'payroll' => 'payroll',
        'employees' => 'employees',
        'suppliers' => 'suppliers', 'supplier-bills' => 'suppliers', 'supplier-payments' => 'suppliers', 'goods-receipts' => 'suppliers',
        'assets' => 'assets',
        'budgets' => 'budgets',
        'attendance' => 'attendance',
        'transport' => 'transport',
        'inventory' => 'inventory',
        'reports' => 'reports',
        'sms' => 'sms',
        'audit-logs' => 'audit',
        'exams' => 'exams', 'subjects' => 'exams', 'grading-scale' => 'exams', 'class-subjects' => 'exams', 'teacher-assignments' => 'exams', 'my-teaching' => 'exams', 'exam-comment-bands' => 'exams',
    ];

    /** Bump when new permissions join the vocabulary, so schools that already switched on get the new defaults too. */
    private const SEED_VERSION = 3;

    public static function enabled(): bool
    {
        return Tenant::active() && (bool) (Tenant::school()?->settings['access']['enforce'] ?? false);
    }

    /** The permission this request needs, or null if the route is not governed. */
    public static function required(Request $request): ?string
    {
        $path = trim(preg_replace('#^api/#', '', $request->path()), '/');
        $module = self::MODULES[explode('/', $path)[0]] ?? null;
        if ($module === null) {
            return null;
        }

        $method = $request->method();
        $read = in_array($method, ['GET', 'HEAD'], true);

        // A pupil's exam history is part of the exam module, though it hangs off /students.
        if (str_contains($path, 'exam-history')) {
            return 'exams.view';
        }

        $permission = match ($module) {
            'sms' => 'sms.send',
            'audit' => 'audit.view',
            'exams' => self::examPermission($path, $method, $read),
            'reports' => $read && ! preg_match('#/(pdf|excel|xlsx)$#', $path) ? 'reports.view' : 'reports.export',
            'attendance' => $read ? 'attendance.view' : 'attendance.mark',
            'transport' => $read ? 'transport.view' : 'transport.manage',
            'inventory' => $read ? 'inventory.view' : 'inventory.manage',
            default => $module.'.'.self::action($path, $method, $read),
        };

        return in_array($permission, self::vocabulary(), true) ? $permission : null;
    }

    /** Exams: reading, entering marks, commenting, managing the set-up, publishing. */
    private static function examPermission(string $path, string $method, bool $read): string
    {
        return match (true) {
            str_ends_with($path, '/publish') || str_ends_with($path, '/unpublish') => 'exams.publish',
            str_contains($path, '/marks/reopen') || str_ends_with($path, '/remind') || str_ends_with($path, '/comments/reopen') => 'exams.manage',
            $path === 'exam-comment-bands' && ! $read => 'exams.manage',
            str_contains($path, '/comments/') && ! $read => 'exams.comment',
            str_contains($path, '/marks') && ! $read => 'exams.enter_marks',
            str_ends_with($path, '/comments') && ! $read => 'exams.comment',
            $read => 'exams.view',
            default => 'exams.manage',
        };
    }

    private static function action(string $path, string $method, bool $read): string
    {
        return match (true) {
            str_contains($path, 'approve') => 'approve',
            str_contains($path, 'mark-paid') => 'mark_paid',
            str_contains($path, 'dispose') => 'dispose',
            str_ends_with($path, '/activate') || str_ends_with($path, '/close') => 'activate',
            str_starts_with($path, 'bulk-import') => 'bulk_import',
            str_starts_with($path, 'clearance/issue') => 'issue',
            str_starts_with($path, 'invoices/generate') => 'generate',
            // Entering the password that unlocks a fee change is part of editing fees, not creating one.
            str_starts_with($path, 'primary-fee-categories/unlock') => 'edit',
            $read => 'view',
            $method === 'DELETE' => 'delete',
            in_array($method, ['PUT', 'PATCH'], true) => 'edit',
            default => 'create',
        };
    }

    /** @return list<string> */
    public static function vocabulary(): array
    {
        return collect(RolePermissionController::allPermissions())->flatten()->all();
    }

    /** @return list<string> the permissions that this feature governs */
    private static function governed(): array
    {
        $modules = [...array_unique(array_values(self::MODULES)), 'dashboard'];

        return array_values(array_filter(
            self::vocabulary(),
            fn ($p) => in_array(explode('.', $p)[0], $modules, true),
        ));
    }

    /** What a role reaches today through its route-level role check, so switching on loses nobody anything. */
    public static function defaultsFor(string $role): array
    {
        $held = fn (string $p) => str_ends_with($p, '_restricted')
            || in_array($p, ['inventory.adjustment', 'expenses.approve', 'audit.view'], true);

        if ($role === 'accountant') {
            return array_values(array_filter(self::governed(), fn ($p) => ! $held($p)));
        }
        if (in_array($role, ['academic_pri', 'academic_sec', 'head_teacher', 'headmaster'], true)) {
            return ['dashboard.view', 'attendance.view', 'attendance.mark', 'exams.view', 'exams.enter_marks', 'exams.comment', 'exams.manage', 'exams.publish'];
        }
        if ($role === 'teacher') {
            return ['dashboard.view', 'exams.view', 'exams.enter_marks'];
        }
        if (in_array($role, ['teacher_pri', 'teacher_sec'], true)) {
            return ['dashboard.view', 'attendance.view', 'attendance.mark', 'exams.view', 'exams.enter_marks', 'exams.comment'];
        }

        return [];
    }

    /** Run the one-off default seeding for this school if it has not been done for the current vocabulary. */
    public static function ensureSeeded(): void
    {
        $school = Tenant::school();
        if (! Tenant::active() || ! $school) {
            return;
        }
        $settings = $school->settings ?? [];
        $access = (array) ($settings['access'] ?? []);
        if ((int) ($access['seeded'] ?? 0) >= self::SEED_VERSION) {
            return;
        }

        self::seedDefaults();
        $settings['access'] = array_merge($access, ['seeded' => self::SEED_VERSION]);
        $school->update(['settings' => $settings]);
    }

    /**
     * Add to each role the permissions it effectively has today through its route-level role check.
     * Purely additive (older names such as students.view that the seeder also used overlap, so a role
     * can hold some already), and run once, the first time a school switches enforcement on; after
     * that the owner's edits are theirs.
     */
    public static function seedDefaults(): void
    {
        foreach (self::vocabulary() as $name) {
            Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
        }
        foreach (Role::whereNotIn('name', ['superadmin', 'admin'])->get() as $role) {
            if ($defaults = self::defaultsFor($role->name)) {
                $role->givePermissionTo($defaults);
            }
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
