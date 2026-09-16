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
        Schema::create('customer_issue_analyses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('location_id')->constrained()->cascadeOnDelete();
            $table->foreignId('review_id')->constrained()->cascadeOnDelete();

            /*
             * Shadow store for Step 26A Customer Issue Intelligence. It is
             * deliberately separate from review_risk_alerts: the VNext engine
             * never mutates production alert rows while it is proven.
             */
            $table->string('prompt_version');
            $table->string('playbook_version')->nullable();
            $table->string('provider')->nullable();
            $table->string('model')->nullable();

            $table->boolean('needs_business_action')->default(false);
            $table->string('priority')->index();
            $table->string('primary_issue_code')->index();
            $table->json('issue_codes')->nullable();
            $table->text('what_happened')->nullable();
            $table->text('recommended_next_step')->nullable();
            $table->string('reply_timing')->nullable();
            $table->text('customer_recovery_goal')->nullable();
            $table->json('things_to_check')->nullable();
            $table->boolean('policy_review_needed')->default(false);
            $table->text('policy_reason')->nullable();
            $table->boolean('sensitive')->default(false);

            /*
             * Deterministic recurrence facts (30 / previous 30 / 90 days) are
             * computed from this table, never by the model.
             */
            $table->json('recurrence')->nullable();

            $table->unsignedInteger('input_tokens')->nullable();
            $table->unsignedInteger('output_tokens')->nullable();
            $table->unsignedInteger('latency_ms')->nullable();
            $table->boolean('contract_valid')->default(true);
            $table->string('failure_reason')->nullable();
            $table->timestamp('analyzed_at')->nullable()->index();
            $table->timestamps();

            $table->unique(['tenant_id', 'review_id', 'prompt_version'], 'customer_issue_analyses_unique_per_review');
            $table->index(['tenant_id', 'location_id', 'primary_issue_code'], 'customer_issue_analyses_recurrence_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('customer_issue_analyses');
    }
};
