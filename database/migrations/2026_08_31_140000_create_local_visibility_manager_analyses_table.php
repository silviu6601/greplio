<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Step 4B.2 — persisted Local Visibility Manager AI analysis.
     *
     * One row per generated analysis (append history; the current accepted
     * analysis is the latest accepted row for the tenant+location whose
     * decision_fingerprint matches the current deterministic decision).
     * Stores only normalized text fields and safe usage metadata — never
     * provider keys, raw prompts, or raw provider responses.
     */
    public function up(): void
    {
        Schema::create('local_visibility_manager_analyses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('location_id')->constrained()->cascadeOnDelete();
            $table->string('decision_fingerprint', 64)->index();
            $table->string('prompt_version', 40);
            $table->string('status', 40)->index();
            $table->text('summary')->nullable();
            $table->text('why_it_matters')->nullable();
            $table->text('recommendation')->nullable();
            $table->text('greplio_next_step')->nullable();
            $table->text('caveat')->nullable();
            $table->string('provider', 40)->nullable();
            $table->string('model', 80)->nullable();
            $table->unsignedInteger('input_tokens')->nullable();
            $table->unsignedInteger('output_tokens')->nullable();
            $table->unsignedInteger('reasoning_tokens')->nullable();
            $table->unsignedInteger('latency_ms')->nullable();
            $table->string('request_id', 120)->nullable();
            $table->timestamp('generated_at')->nullable();
            $table->string('failure_code', 120)->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'location_id', 'status', 'generated_at'], 'lvma_tenant_loc_status_generated_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('local_visibility_manager_analyses');
    }
};
