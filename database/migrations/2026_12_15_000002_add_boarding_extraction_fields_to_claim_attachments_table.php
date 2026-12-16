<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('claim_attachments', function (Blueprint $table) {
            $table->json('boarding_extracted_data')->nullable()->after('content_safety_checked_at');
            $table->string('boarding_status', 32)->nullable()->after('boarding_extracted_data');
            $table->text('boarding_error')->nullable()->after('boarding_status');
            $table->timestamp('boarding_processed_at')->nullable()->after('boarding_error');
        });
    }

    public function down(): void
    {
        Schema::table('claim_attachments', function (Blueprint $table) {
            $table->dropColumn(['boarding_extracted_data', 'boarding_status', 'boarding_error', 'boarding_processed_at']);
        });
    }
};
