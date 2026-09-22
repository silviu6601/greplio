<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Step 32C — shadow-only Review Growth Manager persistence.
 *
 * This table never drives production sending, approval or scheduling. It keeps
 * one shadow analysis per location (fingerprinted), so unchanged evidence is
 * reused with zero AI calls and a provider failure keeps the last good result.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('review_growth_analyses')) {
            return;
        }

        Schema::create('review_growth_analyses', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('location_id')->constrained()->cascadeOnDelete();
            $table->string('prompt_version');
            $table->string('playbook_version');
            $table->string('context_fingerprint', 64);
            $table->string('status')->default('pending');
            $table->string('data_state')->nullable();
            $table->string('decision')->nullable();
            $table->string('gate_outcome')->nullable();
            $table->text('reason_summary')->nullable();
            $table->string('customer_message')->nullable();
            $table->string('recommended_channel')->nullable();
            $table->string('suggested_campaign_goal')->nullable();
            $table->string('confidence_basis')->nullable();
            $table->json('evidence_refs')->nullable();
            $table->json('verification_plan')->nullable();
            $table->json('evidence')->nullable();
            $table->json('prepared_work')->nullable();
            $table->json('message_intelligence')->nullable();
            $table->json('safety')->nullable();
            $table->json('payload')->nullable();
            $table->string('provider')->nullable();
            $table->string('model')->nullable();
            $table->unsignedInteger('input_tokens')->nullable();
            $table->unsignedInteger('output_tokens')->nullable();
            $table->unsignedInteger('reasoning_tokens')->nullable();
            $table->float('latency_ms')->nullable();
            $table->string('request_id')->nullable();
            $table->string('failure_reason')->nullable();
            $table->timestamp('generated_at')->nullable();
            $table->timestamps();

            $table->unique(['location_id']);
            $table->index(['tenant_id', 'decision']);
            $table->index(['tenant_id', 'context_fingerprint']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('review_growth_analyses');
    }
};
