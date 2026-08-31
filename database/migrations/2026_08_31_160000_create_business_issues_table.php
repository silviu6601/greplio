<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Step 6A — durable business issues (Issue -> Action -> Outcome V1).
     *
     * One row per (tenant, location, stable issue key). Recurring review
     * themes update the SAME row (deduplicated by issue_key) instead of
     * creating a new issue per sync. Outcome fields stay on the issue so the
     * baseline/current comparison is like-for-like and historical issues are
     * retained. No raw review text is stored.
     */
    public function up(): void
    {
        Schema::create('business_issues', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('location_id')->constrained()->cascadeOnDelete();
            $table->string('issue_type', 80)->index();
            $table->string('issue_key', 191)->index();
            $table->string('title', 255);
            $table->string('summary', 500)->nullable();
            $table->string('source_type', 40)->default('review_theme');
            $table->string('source_fingerprint', 64)->nullable();
            $table->string('severity', 20)->default('medium')->index();
            $table->string('status', 40)->default('open')->index();
            $table->unsignedInteger('evidence_count')->default(0);
            $table->unsignedInteger('current_period_count')->default(0);
            $table->unsignedInteger('previous_period_count')->default(0);
            $table->timestamp('first_observed_at')->nullable();
            $table->timestamp('last_observed_at')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->string('action_status', 40)->default('not_started');
            $table->string('action_resource_type', 60)->nullable();
            $table->unsignedBigInteger('action_resource_id')->nullable();
            $table->timestamp('action_prepared_at')->nullable();
            $table->string('outcome_state', 40)->default('awaiting_outcome_data');
            $table->string('outcome_metric', 60)->nullable();
            $table->unsignedInteger('baseline_value')->nullable();
            $table->unsignedInteger('current_value')->nullable();
            $table->timestamp('outcome_observed_at')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'location_id', 'issue_key'], 'bi_tenant_location_issue_unique');
            $table->index(['tenant_id', 'status'], 'bi_tenant_status_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('business_issues');
    }
};
