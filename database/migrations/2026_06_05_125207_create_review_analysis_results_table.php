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
        Schema::create('review_analysis_results', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('location_id')->constrained()->cascadeOnDelete();
            $table->foreignId('review_id')->constrained()->cascadeOnDelete();
            $table->foreignId('review_analysis_source_id')->nullable()->constrained()->nullOnDelete();
            $table->string('analysis_version')->default('v1');
            $table->string('sentiment')->nullable();
            $table->unsignedTinyInteger('risk_score')->nullable();
            $table->string('risk_level')->nullable();
            $table->boolean('reply_needed')->nullable();
            $table->string('detected_language')->nullable();
            $table->json('topics')->nullable();
            $table->json('complaint_categories')->nullable();
            $table->json('praise_categories')->nullable();
            $table->json('review_highlights')->nullable();
            $table->string('owner_reply_quality')->nullable();
            $table->string('recommended_action')->nullable();
            $table->text('summary')->nullable();
            $table->timestamp('analyzed_at')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'location_id']);
            $table->index('review_id');
            $table->index('review_analysis_source_id');
            $table->index('risk_level');
            $table->index('sentiment');
            $table->index('reply_needed');
            $table->index('analyzed_at');
            $table->unique(['review_id', 'analysis_version'], 'review_analysis_results_review_version_unique');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('review_analysis_results');
    }
};
