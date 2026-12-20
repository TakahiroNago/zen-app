<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('zen_consultations', function (Blueprint $table) {
            // The model's own judgement, made with the summary. Null: never judged (an earlier consultation).
            $table->boolean('ai_concern_has_personal_info')->nullable();
            $table->boolean('ai_response_has_personal_info')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('zen_consultations', function (Blueprint $table) {
            $table->dropColumn(['ai_concern_has_personal_info', 'ai_response_has_personal_info']);
        });
    }
};
