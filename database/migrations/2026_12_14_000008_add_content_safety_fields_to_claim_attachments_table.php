<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('claim_attachments', function (Blueprint $table) {
            $table->string('content_safety_verdict', 32)->nullable()->after('translation_processed_at');
            $table->json('content_safety_categories')->nullable()->after('content_safety_verdict');
            $table->text('content_safety_error')->nullable()->after('content_safety_categories');
            $table->timestamp('content_safety_checked_at')->nullable()->after('content_safety_error');
        });
    }

    public function down(): void
    {
        Schema::table('claim_attachments', function (Blueprint $table) {
            $table->dropColumn(['content_safety_verdict', 'content_safety_categories', 'content_safety_error', 'content_safety_checked_at']);
        });
    }
};
