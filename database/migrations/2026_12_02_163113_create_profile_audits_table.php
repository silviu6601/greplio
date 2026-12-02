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
        Schema::create('profile_audits', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('location_id')->constrained()->cascadeOnDelete();
            $table->foreignId('authorized_snapshot_id')->nullable()->constrained('profile_snapshots')->nullOnDelete();
            $table->foreignId('public_snapshot_id')->nullable()->constrained('profile_snapshots')->nullOnDelete();
            $table->string('status')->default('queued');
            $table->text('summary')->nullable();
            $table->json('findings')->nullable();
            $table->json('capability_matrix')->nullable();
            $table->json('limitations')->nullable();
            $table->foreignId('ai_execution_id')->nullable()->constrained('ai_executions')->nullOnDelete();
            $table->foreignId('ai_cost_reservation_id')->nullable()->constrained('ai_cost_reservations')->nullOnDelete();
            $table->unsignedInteger('prompt_version')->nullable();
            $table->unsignedInteger('knowledge_version')->nullable();
            $table->decimal('estimated_cost_usd', 12, 6)->nullable();
            $table->decimal('provider_confirmed_cost_usd', 12, 6)->nullable();
            $table->string('cost_basis')->nullable();
            $table->string('error_code')->nullable();
            $table->text('error_message')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamp('retention_expires_at')->nullable();
            $table->timestamps();

            $table->index(['location_id', 'created_at']);
            $table->index(['status', 'created_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('profile_audits');
    }
};
