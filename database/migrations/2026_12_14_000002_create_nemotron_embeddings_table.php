<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('nemotron_embeddings', function (Blueprint $table) {
            $table->id();
            $table->string('entity_type', 64);
            $table->unsignedBigInteger('entity_id');
            $table->string('content_hash', 64);
            $table->string('model', 128);
            $table->unsignedInteger('dimensions');
            $table->longText('vector');
            $table->timestamps();

            $table->unique(['entity_type', 'entity_id']);
            $table->index(['entity_type', 'updated_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('nemotron_embeddings');
    }
};
