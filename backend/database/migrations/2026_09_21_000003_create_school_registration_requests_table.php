<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'mysql';

    public function up(): void
    {
        Schema::connection('mysql')->create('school_registration_requests', function (Blueprint $table) {
            $table->id();
            $table->string('school_name');
            $table->string('school_level', 20);        // primary | secondary
            $table->string('contact_name');
            $table->string('contact_phone', 30);
            $table->string('contact_email')->nullable();
            $table->string('contact_role', 60)->nullable(); // owner | director | bursar | etc.
            $table->string('region', 80)->nullable();
            $table->string('district', 80)->nullable();
            $table->string('address')->nullable();
            $table->unsignedInteger('approx_students')->nullable();
            $table->string('preferred_plan', 20)->default('basic');
            $table->text('notes')->nullable();
            $table->string('status', 20)->default('pending'); // pending | approved | rejected
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('review_notes')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->foreignId('school_id')->nullable()->constrained()->nullOnDelete(); // set when provisioned
            $table->timestamps();

            $table->index('status');
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::connection('mysql')->dropIfExists('school_registration_requests');
    }
};
