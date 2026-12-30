<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('expense_categories', function (Blueprint $table) {
            // Self-referential: null = top-level category, non-null = subcategory of that parent
            $table->foreignId('parent_id')
                ->nullable()
                ->after('id')
                ->constrained('expense_categories')
                ->nullOnDelete(); // If parent is deleted, children become top-level (not silently deleted)

            $table->index('parent_id');
        });
    }

    public function down(): void
    {
        Schema::table('expense_categories', function (Blueprint $table) {
            $table->dropForeign(['parent_id']);
            $table->dropIndex(['parent_id']);
            $table->dropColumn('parent_id');
        });
    }
};
