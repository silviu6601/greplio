<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Step 31C — one shadow Action Manager decision per location.
     *
     * Append/update only: no customer or provider workflow is ever mutated from
     * here. An unchanged context fingerprint reuses the stored decision, so a
     * page render, a row click or a drawer open never pays for AI.
     */
    public function up(): void
    {
        Schema::create('local_visibility_action_decisions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->index();
            $table->unsignedBigInteger('location_id')->index();
            $table->string('prompt_version');
            $table->string('playbook_version');
            $table->string('context_fingerprint', 64)->index();
            $table->string('status')->default('ok')->index();
            $table->string('decision')->nullable();
            $table->string('capability')->nullable();
            $table->json('payload')->nullable();
            $table->string('provider')->nullable();
            $table->string('model')->nullable();
            $table->unsignedInteger('input_tokens')->nullable();
            $table->unsignedInteger('output_tokens')->nullable();
            $table->unsignedInteger('reasoning_tokens')->nullable();
            $table->unsignedInteger('latency_ms')->nullable();
            $table->string('request_id')->nullable();
            $table->string('failure_reason')->nullable();
            $table->timestamp('generated_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'location_id'], 'lv_action_decision_tenant_location_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('local_visibility_action_decisions');
    }
};
