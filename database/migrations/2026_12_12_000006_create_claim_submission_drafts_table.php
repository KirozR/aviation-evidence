<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('claim_submission_drafts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('claim_id')->constrained()->cascadeOnDelete();
            $table->foreignId('airline_submission_profile_id')->nullable()->constrained()->nullOnDelete();
            $table->string('airline_name_snapshot')->nullable();
            $table->string('channel_snapshot')->nullable();
            $table->string('subject');
            $table->text('body');
            $table->string('status')->default('draft');
            $table->foreignId('prepared_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('approved_at')->nullable();
            $table->timestamps();

            $table->index('claim_id');
            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('claim_submission_drafts');
    }
};
