<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// The platform's own signature: the superadmin countersigns (with their password) when accepting.
// The school may print the agreement only once this is present.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('service_agreements', function (Blueprint $table) {
            $table->unsignedBigInteger('countersigned_by')->nullable()->after('review_note');
            $table->string('countersigner_name')->nullable()->after('countersigned_by');
            $table->timestamp('countersigned_at')->nullable()->after('countersigner_name');
            $table->string('countersigner_ip', 45)->nullable()->after('countersigned_at');
            $table->string('countersign_hash', 64)->nullable()->after('countersigner_ip');
        });
    }

    public function down(): void
    {
        Schema::table('service_agreements', function (Blueprint $table) {
            $table->dropColumn(['countersigned_by', 'countersigner_name', 'countersigned_at', 'countersigner_ip', 'countersign_hash']);
        });
    }
};
