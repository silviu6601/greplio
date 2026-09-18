<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Step 28A — shadow Google Profile Manager Intelligence, one row per
     * location. It is intelligence evidence only: production profile health
     * decisions and Google Business Profiles are never touched.
     */
    public function up(): void
    {
        Schema::create('google_profile_manager_analyses', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->index();
            $table->unsignedBigInteger('location_id')->index();
            $table->string('prompt_version');
            $table->string('playbook_version')->nullable();
            $table->string('playbook_hash', 64)->nullable();
            $table->string('context_fingerprint', 64)->nullable();
            $table->string('provider')->nullable();
            $table->string('model')->nullable();
            $table->string('profile_state')->nullable();
            $table->json('top_action')->nullable();
            $table->json('other_actions')->nullable();
            $table->json('what_is_good')->nullable();
            $table->json('warnings')->nullable();
            $table->json('facts')->nullable();
            $table->json('capability_audit')->nullable();
            $table->json('raw_response')->nullable();
            $table->boolean('contract_valid')->default(false);
            $table->boolean('capability_corrected')->default(false);
            $table->string('failure_reason')->nullable();
            $table->unsignedInteger('input_tokens')->nullable();
            $table->unsignedInteger('output_tokens')->nullable();
            $table->unsignedInteger('latency_ms')->nullable();
            $table->timestamp('analyzed_at')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'location_id', 'prompt_version'], 'gpma_tenant_location_prompt_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('google_profile_manager_analyses');
    }
};
