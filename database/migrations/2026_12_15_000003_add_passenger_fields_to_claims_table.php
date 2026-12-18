<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('claims', function (Blueprint $table) {
            $table->string('passenger_name')->nullable()->after('booking_ref');
            $table->string('e_ticket_number')->nullable()->after('passenger_name');
        });
    }

    public function down(): void
    {
        Schema::table('claims', function (Blueprint $table) {
            $table->dropColumn(['passenger_name', 'e_ticket_number']);
        });
    }
};
