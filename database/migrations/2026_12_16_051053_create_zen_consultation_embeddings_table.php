<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('zen_consultation_embeddings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('zen_consultation_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('model', 100);
            $table->binary('embedding');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('zen_consultation_embeddings');
    }
};
