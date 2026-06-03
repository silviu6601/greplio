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
        Schema::create('industry_onboarding_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('industry');
            $table->json('default_risk_keywords')->nullable();
            $table->string('default_brand_voice_tone')->nullable();
            $table->text('default_qr_review_request_wording')->nullable();
            $table->json('default_recommended_task_templates')->nullable();
            $table->text('compliance_notes')->nullable();
            $table->timestamp('applied_at')->nullable();
            $table->timestamps();

            $table->unique('tenant_id');
            $table->index('industry');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('industry_onboarding_settings');
    }
};
