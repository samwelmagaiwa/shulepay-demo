<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Central table: the electronic service agreement between the platform and a school.
// `content` is the exact text the school was shown and signed; it is never edited afterwards.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('service_agreements', function (Blueprint $table) {
            $table->id();
            $table->string('reference', 24)->nullable()->unique();
            $table->foreignId('school_id')->constrained('schools')->cascadeOnDelete();

            // submitted → accepted → active   (or submitted → rejected)
            $table->string('status', 12)->default('submitted')->index();

            // What was agreed
            $table->string('plan', 12);
            $table->unsignedSmallInteger('months');
            $table->unsignedInteger('student_count');
            $table->unsignedBigInteger('price_per_student_cents');
            $table->unsignedBigInteger('amount_cents');
            $table->string('currency', 3)->default('TZS');

            // The document and its proof
            $table->string('contract_version', 20);
            $table->string('locale', 5);
            $table->longText('content');                 // JSON of the signed document
            $table->char('content_hash', 64);
            $table->char('signature_hash', 64);

            // Who signed, when, from where
            $table->unsignedBigInteger('signed_by');
            $table->string('signer_name');
            $table->string('signer_email');
            $table->timestamp('signed_at');
            $table->string('signer_ip', 45)->nullable();
            $table->string('signer_user_agent', 255)->nullable();

            // The platform's decision
            $table->unsignedBigInteger('reviewed_by')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->string('review_note', 500)->nullable();
            $table->timestamp('activated_at')->nullable();

            $table->timestamps();
            $table->index(['school_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('service_agreements');
    }
};
