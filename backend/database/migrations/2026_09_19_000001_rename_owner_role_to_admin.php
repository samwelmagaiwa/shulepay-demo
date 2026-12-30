<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Rename role in central DB
        DB::table('roles')->where('name', 'owner')->update(['name' => 'admin']);

        // Update any cached model_has_roles entries (Spatie stores role name on the pivot)
        // Spatie uses role_id on the pivot, so the role rename above is sufficient.
    }

    public function down(): void
    {
        DB::table('roles')->where('name', 'admin')->update(['name' => 'owner']);
    }
};
