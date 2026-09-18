<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Step 28B.1 — one persistent Profile Health issue per actionable
     * improvement.
     *
     * The stable identity is tenant + location + issue_key, so a refreshed plan
     * updates the existing row instead of creating a duplicate. Resolved and
     * dismissed rows are preserved as history.
     */
    public function up(): void
    {
        Schema::create('google_profile_health_issues', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->index();
            $table->unsignedBigInteger('location_id')->index();
            $table->string('issue_key');
            $table->string('issue_role')->default('next');
            $table->string('priority');
            $table->string('title');
            $table->text('why_it_matters');
            $table->text('how_to_fix_summary');
            $table->json('how_to_fix_steps')->nullable();
            $table->string('how_to_fix_source')->nullable();
            $table->string('action_capability');
            $table->string('action_type')->nullable();
            $table->string('status')->default('needs_action')->index();
            $table->string('resolution_source')->nullable();
            $table->string('condition_signature', 64)->nullable();
            $table->timestamp('first_detected_at');
            $table->timestamp('last_detected_at');
            $table->timestamp('last_verified_at')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->unsignedBigInteger('resolved_by')->nullable();
            $table->timestamp('verified_fixed_at')->nullable();
            $table->timestamp('dismissed_at')->nullable();
            $table->unsignedBigInteger('dismissed_by')->nullable();
            $table->string('dismissal_reason')->nullable();
            $table->string('dismissal_note')->nullable();
            $table->json('fact_basis')->nullable();
            $table->json('plan_provenance')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'location_id', 'issue_key'], 'gphi_tenant_location_key_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('google_profile_health_issues');
    }
};
