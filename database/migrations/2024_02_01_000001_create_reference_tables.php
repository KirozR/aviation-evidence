<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('countries', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('code', 2)->unique();
            $table->string('region')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('airports', function (Blueprint $table) {
            $table->id();
            $table->string('iata_code', 3)->unique();
            $table->string('name');
            $table->string('city')->nullable();
            $table->foreignId('country_id')->constrained()->cascadeOnDelete();
            $table->string('region')->nullable();
            $table->decimal('latitude', 10, 8)->nullable();
            $table->decimal('longitude', 11, 8)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('airlines', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('iata_code', 2)->nullable();
            $table->foreignId('country_id')->nullable()->constrained()->nullOnDelete();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('eoc_events', function (Blueprint $table) {
            $table->id();
            $table->string('event_type');
            $table->text('description')->nullable();
            $table->date('start_date');
            $table->date('end_date')->nullable();
            $table->foreignId('country_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('airport_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('airline_id')->nullable()->constrained()->nullOnDelete();
            $table->enum('scope', ['airport', 'country', 'airline', 'global'])->default('airport');
            $table->string('source_url')->nullable();
            $table->string('source_name')->nullable();
            $table->enum('grade', ['official_record', 'reputable_reporting', 'unverified_lead'])->default('unverified_lead');
            $table->json('affected_airports')->nullable();
            $table->boolean('is_verified')->default(false);
            $table->timestamps();

            $table->index(['start_date', 'end_date']);
            $table->index(['country_id']);
            $table->index(['airport_id']);
            $table->index(['airline_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('eoc_events');
        Schema::dropIfExists('airlines');
        Schema::dropIfExists('airports');
        Schema::dropIfExists('countries');
    }
};
