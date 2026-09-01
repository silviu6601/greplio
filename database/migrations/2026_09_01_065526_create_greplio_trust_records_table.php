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
        Schema::create('greplio_trust_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('location_id')->nullable()->constrained()->nullOnDelete();
            $table->string('correlation_id')->index();
            $table->string('source_manager')->nullable();
            $table->string('action_type');
            $table->string('risk_class')->nullable();
            $table->string('resource_type')->nullable();
            $table->unsignedBigInteger('resource_id')->nullable();
            $table->string('event_type');
            $table->string('actor_type')->default('greplio');
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->foreignId('policy_id')->nullable()->constrained('greplio_autonomy_policies')->nullOnDelete();
            $table->text('decision_reason')->nullable();
            $table->string('verification_state')->nullable();
            $table->string('outcome_state')->nullable();
            $table->string('limit_state')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamp('occurred_at')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'event_type', 'occurred_at'], 'trust_event_scope');
            $table->index(['tenant_id', 'location_id', 'action_type', 'occurred_at'], 'trust_location_action');
            $table->index(['tenant_id', 'resource_type', 'resource_id'], 'trust_resource');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('greplio_trust_records');
    }
};
