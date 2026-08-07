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
        Schema::create('location_seo_event_post_ideas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id');
            $table->foreignId('location_id')->nullable();
            $table->string('idea_key')->nullable();
            $table->string('theme')->nullable();
            $table->string('title')->nullable();
            $table->string('status')->default('draft');
            $table->text('suggested_post_text')->nullable();
            $table->text('suggested_post_short_text')->nullable();
            $table->string('suggested_cta')->nullable();
            $table->text('suggested_photo_brief')->nullable();
            $table->text('why_this_helps')->nullable();
            $table->text('what_to_verify')->nullable();
            $table->json('source_opportunity_ids')->nullable();
            $table->json('source_domains')->nullable();
            $table->unsignedInteger('source_count')->default(0);
            $table->boolean('needs_source_check')->default(false);
            $table->string('brand_voice_business_type')->nullable();
            $table->string('brand_voice_tone')->nullable();
            $table->string('ai_provider')->nullable();
            $table->string('ai_model')->nullable();
            $table->json('quality_flags')->nullable();
            $table->timestamp('generated_at')->nullable();
            $table->timestamp('dismissed_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'status']);
            $table->index(['tenant_id', 'location_id']);
            $table->index('idea_key');
            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
            $table->foreign('location_id')->references('id')->on('locations')->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('location_seo_event_post_ideas');
    }
};
