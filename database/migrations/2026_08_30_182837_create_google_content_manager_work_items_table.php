<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    /**
     * Durable Content Manager work memory (Step 3D.1).
     *
     * One record per tenant+location work stream: prevents the daily
     * scheduler from repeatedly hammering the same failed work item and
     * preserves operational truth (attempts, cooldown, outcome class).
     * Never stores API keys, authorization headers, or full provider
     * responses — only safe summaries in last_error_summary/metadata.
     */
    public function up(): void
    {
        Schema::create('google_content_manager_work_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('location_id')->constrained()->cascadeOnDelete();
            $table->string('work_type')->default('content_preparation')->index();
            $table->string('stage')->index();
            $table->string('status')->index();
            $table->string('candidate_type')->nullable();
            $table->unsignedBigInteger('candidate_id')->nullable()->index();
            $table->foreignId('post_id')->nullable()->constrained('location_seo_suggestions')->nullOnDelete();
            $table->unsignedInteger('attempt_count')->default(0);
            $table->timestamp('last_attempt_at')->nullable();
            $table->timestamp('next_attempt_at')->nullable()->index();
            $table->string('failure_class')->nullable();
            $table->string('failure_code')->nullable();
            $table->string('last_error_summary')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'location_id', 'stage', 'status'], 'gcm_work_items_tenant_loc_stage_status_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('google_content_manager_work_items');
    }
};
