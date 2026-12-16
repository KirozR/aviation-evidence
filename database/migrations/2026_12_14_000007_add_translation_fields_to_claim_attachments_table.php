<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('claim_attachments', function (Blueprint $table) {
            $table->longText('ocr_text_translated')->nullable()->after('safety_checked_at');
            $table->longText('transcript_translated')->nullable()->after('ocr_text_translated');
            $table->string('translation_source_language', 16)->nullable()->after('transcript_translated');
            $table->text('translation_error')->nullable()->after('translation_source_language');
            $table->timestamp('translation_processed_at')->nullable()->after('translation_error');
        });
    }

    public function down(): void
    {
        Schema::table('claim_attachments', function (Blueprint $table) {
            $table->dropColumn(['ocr_text_translated', 'transcript_translated', 'translation_source_language', 'translation_error', 'translation_processed_at']);
        });
    }
};
