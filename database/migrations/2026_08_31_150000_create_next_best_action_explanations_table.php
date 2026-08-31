<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Step 5B — persisted Next Best Action executive explanation.
     *
     * Smallest dedicated store for the bounded AI executive explanation of
     * the deterministic NBA winner. The dashboard reads only the latest
     * ACCEPTED row whose decision_fingerprint matches the current winner.
     * Never stores secrets, full review text, or raw provider responses.
     */
    public function up(): void
    {
        Schema::create('next_best_action_explanations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('winner_stable_key', 120)->index();
            $table->string('decision_fingerprint', 64)->index();
            $table->string('prompt_version', 40);
            $table->string('status', 40)->index();
            $table->text('priority_summary')->nullable();
            $table->text('why_now')->nullable();
            $table->text('greplio_already_did')->nullable();
            $table->text('after_you_act')->nullable();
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

            $table->index(['tenant_id', 'status', 'generated_at'], 'nbe_tenant_status_generated_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('next_best_action_explanations');
    }
};
