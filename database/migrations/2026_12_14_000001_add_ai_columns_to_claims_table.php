<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('claims', function (Blueprint $table) {
            // Perplexity Decider triage output (advisory only).
            $table->json('ai_triage')->nullable();
            $table->timestamp('ai_triaged_at')->nullable();

            // NVIDIA NIM research output (cited evidence leads).
            $table->json('ai_research')->nullable();
            $table->timestamp('ai_researched_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('claims', function (Blueprint $table) {
            $table->dropColumn(['ai_triage', 'ai_triaged_at', 'ai_research', 'ai_researched_at']);
        });
    }
};
