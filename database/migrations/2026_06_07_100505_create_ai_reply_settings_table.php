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
        Schema::create('ai_reply_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('location_id')->nullable()->constrained()->cascadeOnDelete();
            $table->boolean('enabled')->default(false)->index();
            $table->string('provider')->default('openai')->index();
            $table->string('model')->nullable();
            $table->string('prompt_version')->default('v1');
            $table->string('reasoning_effort')->nullable()->default('low');
            $table->unsignedInteger('max_output_tokens')->nullable();
            $table->unsignedInteger('max_length')->nullable()->default(900);
            $table->string('seo_mode')->default('balanced');
            $table->string('tone')->nullable();
            $table->string('approval_mode')->default('always_review');
            $table->boolean('allow_ai_for_high_risk')->default(true);
            $table->boolean('allow_ai_for_critical_risk')->default(false);
            $table->unsignedTinyInteger('require_approval_for_rating_lte')->nullable()->default(3);
            $table->json('forbidden_phrases')->nullable();
            $table->json('approved_phrases')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index('tenant_id');
            $table->index(['tenant_id', 'location_id']);
            $table->unique(['tenant_id', 'location_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('ai_reply_settings');
    }
};
