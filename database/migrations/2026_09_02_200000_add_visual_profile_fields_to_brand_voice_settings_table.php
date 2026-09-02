<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Step 20C — business visual profile lives on the canonical per-client
     * Brand Voice setting row (one row per tenant). These fields describe
     * visual preference/mood, never factual premises, staff or products.
     */
    public function up(): void
    {
        Schema::table('brand_voice_settings', function (Blueprint $table): void {
            $table->string('visual_style', 120)->nullable();
            $table->json('preferred_subjects')->nullable();
            $table->string('people_policy', 40)->default('natural_lifestyle');
            $table->string('environment_policy', 40)->default('neutral');
            $table->json('brand_color_hints')->nullable();
            $table->string('image_tone', 120)->nullable();
            $table->string('preferred_composition', 120)->nullable();
            $table->json('avoid_list')->nullable();
            $table->text('custom_visual_instructions')->nullable();
            $table->string('ai_image_policy', 40)->default('ai_allowed');
        });
    }

    public function down(): void
    {
        Schema::table('brand_voice_settings', function (Blueprint $table): void {
            $table->dropColumn([
                'visual_style',
                'preferred_subjects',
                'people_policy',
                'environment_policy',
                'brand_color_hints',
                'image_tone',
                'preferred_composition',
                'avoid_list',
                'custom_visual_instructions',
                'ai_image_policy',
            ]);
        });
    }
};
