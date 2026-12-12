<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('court_decisions', function (Blueprint $table) {
            $table->id();
            $table->string('case_name');
            $table->string('citation')->nullable();
            $table->string('court');
            $table->enum('jurisdiction', ['EC261', 'UK261', 'Both'])->default('EC261');
            $table->date('decision_date');
            $table->foreignId('country_id')->nullable()->constrained()->nullOnDelete();
            $table->text('principle');
            $table->text('summary')->nullable();
            $table->string('source_url')->nullable();
            $table->string('source_name')->nullable();
            $table->boolean('is_verified')->default(false);
            $table->timestamps();

            $table->index('decision_date');
            $table->index('jurisdiction');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('court_decisions');
    }
};
