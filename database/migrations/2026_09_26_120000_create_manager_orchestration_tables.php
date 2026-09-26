<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Step 42 — operational manager evidence: one run per tenant execution, the
 * per-component execution evidence, the customer-safe factual work log and the
 * deduplicated manager digest.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('manager_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('trigger')->default('scheduled');
            $table->string('status')->default('RUNNING');
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->unsignedInteger('locations_considered')->default(0);
            $table->unsignedInteger('components_due')->default(0);
            $table->unsignedInteger('components_executed')->default(0);
            $table->unsignedInteger('components_skipped')->default(0);
            $table->unsignedInteger('safe_work_prepared')->default(0);
            $table->unsignedInteger('needs_you_count')->default(0);
            $table->unsignedInteger('ready_for_you_count')->default(0);
            $table->unsignedInteger('handled_count')->default(0);
            $table->unsignedInteger('warnings_count')->default(0);
            $table->unsignedInteger('ai_calls')->default(0);
            $table->unsignedInteger('provider_calls')->default(0);
            $table->unsignedInteger('duration_ms')->default(0);
            $table->string('version')->default('step42:v1');
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'status'], 'mr_tenant_status');
            $table->index(['tenant_id', 'started_at'], 'mr_tenant_started');
        });

        Schema::create('manager_run_components', function (Blueprint $table) {
            $table->id();
            $table->foreignId('manager_run_id')->constrained('manager_runs')->cascadeOnDelete();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('location_id')->nullable()->constrained('locations')->nullOnDelete();
            $table->string('component_key');
            $table->string('status');
            $table->string('due_reason')->nullable();
            $table->string('skip_reason')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->unsignedInteger('ai_calls')->default(0);
            $table->unsignedInteger('provider_calls')->default(0);
            $table->unsignedInteger('work_items_created')->default(0);
            $table->string('human_attention_state')->nullable();
            $table->string('error_code')->nullable();
            $table->string('dedupe_key');
            $table->timestamps();

            $table->unique('dedupe_key', 'mrc_dedupe_key');
            $table->index(['tenant_id', 'component_key', 'completed_at'], 'mrc_tenant_component');
        });

        Schema::create('manager_activity_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('location_id')->nullable()->constrained('locations')->nullOnDelete();
            $table->string('canonical_manager');
            $table->string('activity_type');
            $table->timestamp('occurred_at');
            $table->string('source_reference')->nullable();
            $table->string('display_summary');
            $table->boolean('human_attention_required')->default(false);
            $table->boolean('safe_internal_work')->default(true);
            $table->foreignId('manager_run_id')->nullable()->constrained('manager_runs')->nullOnDelete();
            $table->string('dedupe_key');
            $table->timestamps();

            $table->unique('dedupe_key', 'mae_dedupe_key');
            $table->index(['tenant_id', 'occurred_at'], 'mae_tenant_occurred');
        });

        Schema::create('manager_digests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('manager_run_id')->nullable()->constrained('manager_runs')->nullOnDelete();
            $table->string('period_key');
            $table->string('material_fingerprint');
            $table->unsignedInteger('needs_you_count')->default(0);
            $table->unsignedInteger('ready_for_you_count')->default(0);
            $table->unsignedInteger('handled_count')->default(0);
            $table->json('body')->nullable();
            $table->boolean('notification_created')->default(false);
            $table->timestamps();

            $table->unique(['tenant_id', 'period_key', 'material_fingerprint'], 'md_tenant_period_material');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('manager_digests');
        Schema::dropIfExists('manager_activity_entries');
        Schema::dropIfExists('manager_run_components');
        Schema::dropIfExists('manager_runs');
    }
};
