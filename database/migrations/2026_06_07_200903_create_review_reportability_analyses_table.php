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
        Schema::create('review_reportability_analyses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('location_id')->constrained()->cascadeOnDelete();
            $table->foreignId('review_id')->constrained()->cascadeOnDelete();
            $table->foreignId('review_analysis_result_id')->nullable()->constrained()->nullOnDelete();
            $table->string('analysis_version')->default('v1');
            $table->string('policy_source_version')->nullable();
            $table->unsignedTinyInteger('rating')->index();
            $table->string('status')->default('not_checked')->index();
            $table->string('recommended_policy_category')->nullable()->index();
            $table->unsignedTinyInteger('confidence_score')->default(0);
            $table->string('confidence_level')->nullable();
            $table->json('evidence_snippets')->nullable();
            $table->json('matched_signals')->nullable();
            $table->json('missing_evidence')->nullable();
            $table->string('recommended_google_reason')->nullable();
            $table->text('suggested_report_note')->nullable();
            $table->text('suggested_public_response')->nullable();
            $table->json('owner_action_checklist')->nullable();
            $table->text('disclaimer')->nullable();
            $table->string('report_url')->nullable();
            $table->boolean('original_review_url_present')->default(false);
            $table->timestamp('manually_reported_at')->nullable()->index();
            $table->foreignId('manually_reported_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('report_status')->nullable()->default('not_reported');
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index('tenant_id');
            $table->index('location_id');
            $table->index('review_id');
            $table->index(['tenant_id', 'location_id']);
            $table->unique(['review_id', 'analysis_version'], 'review_reportability_review_version_unique');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('review_reportability_analyses');
    }
};
