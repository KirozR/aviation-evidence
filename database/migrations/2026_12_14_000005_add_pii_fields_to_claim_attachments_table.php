<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('claim_attachments', function (Blueprint $table) {
            $table->json('pii_entities')->nullable()->after('transcript_processed_at');
            $table->longText('ocr_text_redacted')->nullable()->after('pii_entities');
            $table->longText('transcript_redacted')->nullable()->after('ocr_text_redacted');
            $table->text('pii_error')->nullable()->after('transcript_redacted');
            $table->timestamp('pii_processed_at')->nullable()->after('pii_error');
        });
    }

    public function down(): void
    {
        Schema::table('claim_attachments', function (Blueprint $table) {
            $table->dropColumn(['pii_entities', 'ocr_text_redacted', 'transcript_redacted', 'pii_error', 'pii_processed_at']);
        });
    }
};
