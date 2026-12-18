<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('claim_legs', function (Blueprint $table) {
            $table->foreignId('arr_eoc_event_id')->nullable()->after('eoc_event_id')->constrained('eoc_events')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('claim_legs', function (Blueprint $table) {
            $table->dropForeign(['arr_eoc_event_id']);
            $table->dropColumn('arr_eoc_event_id');
        });
    }
};
