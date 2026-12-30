<?php

namespace App\Actions;

use App\Models\School;
use App\Models\Subscription;
use App\Models\User;
use App\Services\AaPanelService;
use App\Services\TenancyManager;
use Database\Seeders\TenantRolesPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Provisions a tenant database for a school:
 *   1. Creates an isolated MySQL database (app user has wildcard tenant_% grant)
 *   2. Runs tenant-scoped migrations
 *   3. Seeds default roles and permissions
 *   4. Creates a trial subscription in the central database
 *
 * Intentionally not coupled to HTTP or CLI --" call from a Job, a Command, or a test.
 */
final class ProvisionSchool
{
    public function __construct(
        private readonly TenancyManager $tenancy,
        private readonly AaPanelService $panel,
    ) {}

    /**
     * @throws \RuntimeException if the school is already provisioned
     */
    /**
     * @param  int  $trialDays  Number of trial days (ignored when $trialPlan is null — paid provision)
     * @param  string|null  $trialPlan  'basic'|'pro'|'enterprise' for a trial, null for a paid activation
     */
    public function execute(School $school, int $trialDays = 14, ?string $trialPlan = 'basic'): ProvisionSchoolResult
    {
        if ($school->is_provisioned) {
            throw new \RuntimeException("School [{$school->slug}] is already provisioned.");
        }

        $dbName = $this->buildDatabaseName($school->slug);

        // MySQL DDL statements (CREATE DATABASE, CREATE TABLE from migrations)
        // issue implicit commits and cannot be wrapped in a transaction.
        // Steps are executed sequentially; the controller catches any Throwable
        // and deletes the school record to allow a clean retry.

        // 1. Create tenant database
        $this->createDatabase($dbName);

        // 2. Mark school as provisioned
        $school->update([
            'database' => $dbName,
            'is_provisioned' => true,
        ]);

        // 3. Run tenant migrations + seed roles (DDL — cannot be transactional)
        $this->runTenantMigrations($school);
        $this->seedTenantRoles();
        $this->tenancy->end();

        // 4. DML-only: create subscription + owner user (safe to wrap)
        $ownerCredentials = null;
        DB::connection('mysql')->transaction(function () use ($school, $trialDays, $trialPlan, &$ownerCredentials) {
            $this->createTrialSubscription($school, $trialDays, $trialPlan ?? 'basic');
            $ownerCredentials = $this->ensureOwnerUser($school);
        });

        $school->refresh();

        return new ProvisionSchoolResult(
            school: $school,
            database: $dbName,
            trialDays: $trialDays,
            ownerEmail: $ownerCredentials['email'],
            ownerTempPassword: $ownerCredentials['password'],
            ownerCreated: $ownerCredentials['created'],
        );
    }

    private function buildDatabaseName(string $slug): string
    {
        $safe = preg_replace('/[^a-z0-9_]/', '_', strtolower($slug));

        return "tenant_{$safe}";
    }

    private function createDatabase(string $dbName): void
    {
        DB::statement(
            "CREATE DATABASE IF NOT EXISTS `{$dbName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
        );

        // Register the new database with AAPanel so it appears in the panel UI
        // without requiring a manual "Get DB from server / Sync all" click.
        $this->panel->syncDatabases();
    }

    private function runTenantMigrations(School $school): void
    {
        $this->tenancy->initialize($school);

        \Artisan::call('migrate', [
            '--path' => 'database/migrations/tenant',
            '--force' => true,
        ]);
    }

    private function seedTenantRoles(): void
    {
        \Artisan::call('db:seed', [
            '--class' => TenantRolesPermissionsSeeder::class,
            '--force' => true,
        ]);
    }

    /**
     * Create (or locate existing) owner user for the school in the central DB.
     * Returns ['email', 'password', 'created'] -- password is plaintext for one-time display.
     *
     * Uses the school's own email as the admin login (the director's email from registration).
     * Falls back to a system-generated address only when no contact email was provided.
     */
    private function ensureOwnerUser(School $school): array
    {
        $slug = preg_replace('/[^a-z0-9]/', '', strtolower($school->slug));
        $email = $school->email ?: "admin.{$slug}@shulepay.app";

        // Check by school_id+role first, then fall back to email match (handles
        // orphaned users left from a previously failed provision attempt).
        $existing = User::where('school_id', $school->id)
            ->whereHas('roles', fn ($q) => $q->where('name', 'admin'))
            ->orWhere('email', $email)
            ->first();

        if ($existing) {
            // Claim the orphaned user for this school if it doesn't already belong to one
            if (! $existing->school_id) {
                $existing->update(['school_id' => $school->id, 'is_active' => true]);
            }
            $existing->syncRoles(['admin']);

            return ['email' => $existing->email, 'password' => null, 'created' => false];
        }

        $password = Str::random(12);

        $user = User::create([
            'name' => $school->owner_name ?: $school->name.' Admin',
            'email' => $email,
            'password' => Hash::make($password),
            'school_id' => $school->id,
            'must_change_password' => true,
            'is_active' => true,
        ]);

        $user->syncRoles(['admin']);

        return ['email' => $email, 'password' => $password, 'created' => true];
    }

    private function createTrialSubscription(School $school, int $trialDays, string $plan = 'basic'): void
    {
        Subscription::updateOrCreate(
            ['school_id' => $school->id],
            [
                'plan' => $plan,
                'status' => 'trial',
                'trial_ends_at' => now()->addDays($trialDays),
            ]
        );
    }
}
