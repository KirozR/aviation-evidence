<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('claim_attachments', function (Blueprint $table) {
            $table->string('safety_verdict', 32)->nullable()->after('pii_processed_at');
            $table->json('safety_categories')->nullable()->after('safety_verdict');
            $table->text('safety_error')->nullable()->after('safety_categories');
            $table->timestamp('safety_checked_at')->nullable()->after('safety_error');
        });
    }

    public function down(): void
    {
        Schema::table('claim_attachments', function (Blueprint $table) {
            $table->dropColumn(['safety_verdict', 'safety_categories', 'safety_error', 'safety_checked_at']);
        });
    }
};
