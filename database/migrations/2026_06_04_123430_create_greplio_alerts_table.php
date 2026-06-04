<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('greplio_alerts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->onDelete('cascade');
            $table->foreignId('location_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('review_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('review_risk_alert_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('review_reply_draft_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('review_sync_run_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('business_profile_sync_run_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('business_profile_snapshot_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('reputation_task_id')->nullable()->constrained()->nullOnDelete();
            $table->string('alert_type');
            $table->string('status')->default('pending');
            $table->string('severity')->default('info');
            $table->string('alert_key');
            $table->string('custom_key')->nullable();
            $table->string('title');
            $table->text('message')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamp('acknowledged_at')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamp('dismissed_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'alert_key']);
            $table->index(['tenant_id', 'status']);
            $table->index(['tenant_id', 'alert_type']);
            $table->index(['tenant_id', 'location_id']);
            $table->index(['tenant_id', 'severity']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('greplio_alerts');
    }
};
