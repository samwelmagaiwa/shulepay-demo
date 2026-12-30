<?php

namespace App\Services;

use App\Models\School;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

class TenancyManager
{
    private ?School $school = null;

    /**
     * Initialize tenancy for the given school.
     * Configures the 'tenant' connection to point at the school's database,
     * then makes it the default so all models automatically use it.
     */
    public function initialize(School $school): void
    {
        $this->school = $school;

        // Dynamically configure the tenant connection
        config([
            'database.connections.tenant.driver' => 'mysql',
            'database.connections.tenant.host' => env('DB_HOST', '127.0.0.1'),
            'database.connections.tenant.port' => env('DB_PORT', '3306'),
            'database.connections.tenant.database' => $school->database,
            'database.connections.tenant.username' => env('DB_USERNAME'),
            'database.connections.tenant.password' => env('DB_PASSWORD'),
            'database.connections.tenant.charset' => 'utf8mb4',
            'database.connections.tenant.collation' => 'utf8mb4_unicode_ci',
            'database.connections.tenant.prefix' => '',
            'database.connections.tenant.strict' => true,
            'database.connections.tenant.engine' => null,
        ]);

        // Purge any cached connection for this name, then switch default
        DB::purge('tenant');
        DB::setDefaultConnection('tenant');

        // Mark tenancy as active in the container
        app()->instance('tenancy.initialized', true);
        app()->instance('tenancy.school', $school);

        // Also set as active_school for backward-compat with SetActiveSchool/BelongsToSchool
        app()->instance('active_school', $school);

        // Spatie's permission/role cache is a plain in-memory (or configured-store) cache
        // keyed by name + guard, not by database connection. Left alone, a role looked up
        // just before switching into this tenant (or cached from a previous tenant/central
        // request served by the same worker) can be served here as "not found" or as the
        // wrong school's role — e.g. RoleDoesNotExist thrown for a role that the tenant
        // database genuinely has, or (worse) roles/permissions from another school entirely.
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function end(): void
    {
        DB::setDefaultConnection(config('database.default_central', 'mysql'));
        DB::purge('tenant');

        $this->school = null;

        if (app()->bound('tenancy.initialized')) {
            app()->forgetInstance('tenancy.initialized');
        }
        if (app()->bound('tenancy.school')) {
            app()->forgetInstance('tenancy.school');
        }
        if (app()->bound('active_school')) {
            app()->forgetInstance('active_school');
        }

        // See the matching note in initialize(): must not leak this tenant's cached
        // roles/permissions into whatever request (central or another tenant) runs next.
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function isInitialized(): bool
    {
        return app()->bound('tenancy.initialized');
    }

    public function school(): ?School
    {
        return $this->school;
    }
}
