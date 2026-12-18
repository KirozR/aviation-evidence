<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('claim_attachments', function (Blueprint $table) {
            $table->longText('transcript')->nullable()->after('ocr_processed_at');
            $table->string('transcript_model', 128)->nullable()->after('transcript');
            $table->json('transcript_payload')->nullable()->after('transcript_model');
            $table->text('transcript_error')->nullable()->after('transcript_payload');
            $table->timestamp('transcript_processed_at')->nullable()->after('transcript_error');
        });
    }

    public function down(): void
    {
        Schema::table('claim_attachments', function (Blueprint $table) {
            $table->dropColumn(['transcript', 'transcript_model', 'transcript_payload', 'transcript_error', 'transcript_processed_at']);
        });
    }
};
