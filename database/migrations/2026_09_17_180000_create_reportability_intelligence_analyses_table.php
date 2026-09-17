<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Step 27A — shadow store for the vNext Reportability Intelligence engine.
     *
     * It is deliberately separate from review_reportability_analyses: the new
     * engine is proven in shadow mode first and never mutates the production
     * reportability decision, the review, or Google state.
     */
    public function up(): void
    {
        Schema::create('reportability_intelligence_analyses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('location_id')->constrained()->cascadeOnDelete();
            $table->foreignId('review_id')->constrained()->cascadeOnDelete();
            $table->string('prompt_version');
            $table->string('policy_pack_version')->nullable();
            $table->string('context_fingerprint', 64)->nullable();
            $table->string('provider')->nullable();
            $table->string('model')->nullable();
            $table->string('verdict');
            $table->string('policy_category')->nullable();
            $table->text('plain_reason')->nullable();
            $table->json('evidence_from_review')->nullable();
            $table->json('missing_evidence')->nullable();
            $table->string('recommended_action');
            $table->text('customer_guidance')->nullable();
            $table->boolean('sensitive')->default(false);
            $table->boolean('contract_valid')->default(false);
            $table->string('failure_reason')->nullable();
            $table->unsignedInteger('input_tokens')->nullable();
            $table->unsignedInteger('output_tokens')->nullable();
            $table->unsignedInteger('latency_ms')->nullable();
            $table->timestamp('analyzed_at')->nullable();
            $table->timestamp('review_occurred_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'review_id', 'prompt_version'], 'reportability_intelligence_unique_per_review');
            $table->index(['tenant_id', 'location_id', 'verdict'], 'reportability_intelligence_verdict_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reportability_intelligence_analyses');
    }
};
