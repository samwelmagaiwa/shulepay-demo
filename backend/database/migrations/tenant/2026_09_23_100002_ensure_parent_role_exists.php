<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * TenantRolesPermissionsSeeder never created the `parent` role, so a tenant
 * database provisioned before it was added cannot assign it to guardian
 * accounts. Add it where missing; safe to run repeatedly.
 */
return new class extends Migration
{
    public function up(): void
    {
        $exists = DB::table('roles')->where('name', 'parent')->where('guard_name', 'sanctum')->exists();

        if (! $exists) {
            DB::table('roles')->insert([
                'name' => 'parent',
                'guard_name' => 'sanctum',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        // Left in place: removing a role would detach it from existing accounts.
    }
};
