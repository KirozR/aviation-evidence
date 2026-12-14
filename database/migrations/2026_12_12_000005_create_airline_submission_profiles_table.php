<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('airline_submission_profiles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('airline_id')->nullable()->constrained()->nullOnDelete();
            $table->string('airline_name_raw')->unique();
            $table->string('airline_name_bare')->nullable();
            $table->string('iata_code', 2)->nullable();
            $table->string('submission_method')->default('unknown');
            $table->string('submission_raw')->nullable();
            $table->string('main_email')->nullable();
            $table->text('webform_url')->nullable();
            $table->text('submission_link')->nullable();
            $table->boolean('requires_pnr')->default(false);
            $table->boolean('requires_ticket')->default(false);
            $table->string('pnr_ticket_note')->nullable();
            $table->text('requirements')->nullable();
            $table->text('other_links')->nullable();
            $table->string('source_note')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index('iata_code');
            $table->index('airline_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('airline_submission_profiles');
    }
};
