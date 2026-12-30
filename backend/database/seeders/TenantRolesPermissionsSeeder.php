<?php

namespace Database\Seeders;

use App\Enums\UserRole;
use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class TenantRolesPermissionsSeeder extends Seeder
{
    public function run(): void
    {
        // Reset cached roles/permissions for this tenant connection.
        //
        // Guard is 'web' throughout, matching the central seeder (RolePermissionSeeder)
        // and Laravel's default auth guard: assignRole()/hasRole()/the `role:` middleware
        // all resolve against 'web' unless told otherwise. This seeder used to create
        // everything under 'sanctum' instead, so any role assigned to a user created
        // while connected to a tenant database (a new teacher, accountant, or a
        // guardian account created during student registration) failed outright with
        // "There is no role named `x` for guard `web`."
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        $permissions = [
            // Students
            'students.view', 'students.create', 'students.update', 'students.delete',
            // Enrollments
            'enrollments.view', 'enrollments.create', 'enrollments.update', 'enrollments.delete',
            // Finance
            'invoices.view', 'invoices.create', 'invoices.update', 'invoices.delete',
            'payments.view', 'payments.create', 'payments.update', 'payments.delete',
            'expenses.view', 'expenses.create', 'expenses.update', 'expenses.delete',
            // Payroll
            'payroll.view', 'payroll.create', 'payroll.update', 'payroll.delete',
            // Reports
            'reports.view', 'reports.export',
            // Settings
            'settings.view', 'settings.update',
            // Users
            'users.view', 'users.create', 'users.update', 'users.delete',
            // Roles
            'roles.view', 'roles.create', 'roles.update', 'roles.delete',
            // Academics
            'academics.view', 'academics.create', 'academics.update', 'academics.delete',
            // Exams
            'exams.view', 'exams.create', 'exams.update', 'exams.delete',
            // Attendance
            'attendance.view', 'attendance.create', 'attendance.update',
        ];

        foreach ($permissions as $permission) {
            Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
        }

        // Create roles with their default permissions
        $rolePermissions = [
            UserRole::Owner->value => $permissions, // all permissions
            UserRole::HeadTeacher->value => $permissions,
            UserRole::Headmaster->value => $permissions,
            // Parents are gated by role alone (route middleware + own-child checks); they
            // hold no staff permissions, but the role must exist to be assignable.
            UserRole::Parent->value => [],
            UserRole::Accountant->value => [
                'students.view', 'enrollments.view',
                'invoices.view', 'invoices.create', 'invoices.update',
                'payments.view', 'payments.create',
                'expenses.view', 'expenses.create',
                'payroll.view', 'payroll.create', 'payroll.update',
                'reports.view', 'reports.export',
            ],
            UserRole::TeacherPri->value => [
                'students.view', 'enrollments.view',
                'attendance.view', 'attendance.create', 'attendance.update',
                'exams.view', 'exams.create', 'exams.update',
                'academics.view',
            ],
            UserRole::TeacherSec->value => [
                'students.view', 'enrollments.view',
                'attendance.view', 'attendance.create', 'attendance.update',
                'exams.view', 'exams.create', 'exams.update',
                'academics.view',
            ],
            UserRole::Teacher->value => ['exams.view'],
            UserRole::AcademicPri->value => [
                'students.view', 'students.create', 'students.update',
                'enrollments.view', 'enrollments.create', 'enrollments.update',
                'academics.view', 'academics.create', 'academics.update',
                'exams.view', 'exams.create', 'exams.update',
                'attendance.view', 'attendance.create', 'attendance.update',
                'reports.view', 'reports.export',
            ],
            UserRole::AcademicSec->value => [
                'students.view', 'students.create', 'students.update',
                'enrollments.view', 'enrollments.create', 'enrollments.update',
                'academics.view', 'academics.create', 'academics.update',
                'exams.view', 'exams.create', 'exams.update',
                'attendance.view', 'attendance.create', 'attendance.update',
                'reports.view', 'reports.export',
            ],
        ];

        foreach ($rolePermissions as $roleName => $rolePerms) {
            $role = Role::firstOrCreate(['name' => $roleName, 'guard_name' => 'web']);
            $role->syncPermissions($rolePerms);
        }
    }
}
