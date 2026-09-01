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
        Schema::create('greplio_portfolio_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('trigger_type')->default('scheduled');
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->string('status')->default('running');
            $table->unsignedInteger('locations_considered')->default(0);
            $table->unsignedInteger('actions_prepared')->default(0);
            $table->unsignedInteger('actions_auto_executed')->default(0);
            $table->unsignedInteger('actions_waiting_human')->default(0);
            $table->unsignedInteger('blocked_actions')->default(0);
            $table->unsignedInteger('failures')->default(0);
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'status'], 'pr_tenant_status');
            $table->index(['tenant_id', 'started_at'], 'pr_tenant_started');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('greplio_portfolio_runs');
    }
};
