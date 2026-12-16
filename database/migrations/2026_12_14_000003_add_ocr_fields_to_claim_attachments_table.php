<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('claim_attachments', function (Blueprint $table) {
            $table->longText('ocr_text')->nullable()->after('category');
            $table->string('ocr_model', 128)->nullable()->after('ocr_text');
            $table->json('ocr_payload')->nullable()->after('ocr_model');
            $table->text('ocr_error')->nullable()->after('ocr_payload');
            $table->timestamp('ocr_processed_at')->nullable()->after('ocr_error');
        });
    }

    public function down(): void
    {
        Schema::table('claim_attachments', function (Blueprint $table) {
            $table->dropColumn(['ocr_text', 'ocr_model', 'ocr_payload', 'ocr_error', 'ocr_processed_at']);
        });
    }
};
