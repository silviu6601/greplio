<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Step 26B — the customer-facing Customer Issues workflow state.
     *
     * One row per review. It stores no classification of its own: the canonical
     * intelligence stays in customer_issue_analyses and analysis_id points at the
     * analysis the manager is currently working from. This is what keeps the
     * workflow (needs attention / watching / resolved / dismissed) separate from
     * the versioned AI result, so a new analysis can never resurrect a resolved
     * issue or duplicate a row.
     */
    public function up(): void
    {
        Schema::create('customer_issues', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('location_id')->constrained()->cascadeOnDelete();
            $table->foreignId('review_id')->constrained()->cascadeOnDelete();
            $table->foreignId('analysis_id')->nullable()->constrained('customer_issue_analyses')->nullOnDelete();
            $table->string('status')->default('needs_attention');
            $table->timestamp('resolved_at')->nullable();
            $table->timestamp('dismissed_at')->nullable();
            $table->foreignId('updated_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['tenant_id', 'review_id'], 'customer_issues_one_row_per_review');
            $table->index(['tenant_id', 'status'], 'customer_issues_tenant_status_index');
            $table->index(['tenant_id', 'location_id'], 'customer_issues_tenant_location_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('customer_issues');
    }
};
