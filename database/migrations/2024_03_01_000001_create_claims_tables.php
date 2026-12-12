<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('claims', function (Blueprint $table) {
            $table->id();
            $table->string('internal_id')->unique();
            $table->string('booking_ref')->nullable();
            $table->unsignedBigInteger('assigned_to')->nullable();
            $table->foreign('assigned_to')->references('id')->on('users')->nullOnDelete();
            $table->enum('status', ['open', 'in_progress', 'escalated_to_lawyer', 'closed', 'on_hold', 'pending'])->default('open');
            $table->string('refusal_reason')->nullable();
            $table->text('assessor_notes')->nullable();
            $table->enum('jurisdiction', ['EC261', 'UK261'])->default('EC261');
            $table->enum('claim_type', ['delay', 'cancellation', 'denied_boarding', 'missed_connection'])->default('delay');
            $table->integer('compensation_amount')->nullable();
            $table->string('currency', 3)->default('EUR');
            $table->string('eoc_status')->nullable();
            $table->string('eoc_recommendation')->nullable();
            $table->timestamp('assessed_at')->nullable();
            $table->unsignedBigInteger('assessed_by')->nullable();
            $table->foreign('assessed_by')->references('id')->on('users')->nullOnDelete();
            $table->timestamps();

            $table->index('status');
            $table->index('assigned_to');
            $table->index('eoc_status');
        });

        Schema::create('claim_legs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('claim_id')->constrained()->cascadeOnDelete();
            $table->integer('leg_order')->default(1);
            $table->string('flight_number');
            $table->string('airline_name')->nullable();
            $table->string('dep_airport', 3);
            $table->string('arr_airport', 3);
            $table->date('dep_date');
            $table->time('dep_time')->nullable();
            $table->time('arr_time')->nullable();
            $table->integer('delay_minutes')->nullable();
            $table->string('actual_status')->nullable();
            $table->string('eoc_status')->nullable();
            $table->text('eoc_message')->nullable();
            $table->foreignId('eoc_event_id')->nullable()->constrained('eoc_events')->nullOnDelete();
            $table->timestamps();

            $table->index(['claim_id', 'leg_order']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('claim_legs');
        Schema::dropIfExists('claims');
    }
};
