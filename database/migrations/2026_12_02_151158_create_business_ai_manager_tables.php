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
        Schema::create('business_ai_states', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('location_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('status')->default('active');
            $table->string('assessment_status')->default('idle');
            $table->string('assessment_frequency')->default('weekly');
            $table->json('objectives')->nullable();
            $table->json('operational_constraints')->nullable();
            $table->json('confirmed_contact')->nullable();
            $table->timestamp('last_assessment_started_at')->nullable();
            $table->timestamp('last_successful_assessment_at')->nullable();
            $table->timestamp('next_assessment_at')->nullable();
            $table->timestamp('last_job_dispatched_at')->nullable();
            $table->unsignedInteger('assessment_count')->default(0);
            $table->string('last_error_category')->nullable();
            $table->text('last_error_message')->nullable();
            $table->timestamps();

            $table->index(['status', 'next_assessment_at']);
            $table->index(['tenant_id', 'assessment_status']);
        });

        Schema::create('business_facts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('location_id')->constrained()->cascadeOnDelete();
            $table->string('key');
            $table->unsignedInteger('version')->default(1);
            $table->string('category')->default('profile');
            $table->json('value')->nullable();
            $table->string('source_type');
            $table->string('source_reference')->nullable();
            $table->string('source_title')->nullable();
            $table->timestamp('observed_at');
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->timestamp('fresh_until')->nullable();
            $table->string('verification_status');
            $table->timestamp('superseded_at')->nullable();
            $table->timestamps();

            $table->unique(['location_id', 'key', 'version']);
            $table->index(['location_id', 'key', 'superseded_at']);
            $table->index(['tenant_id', 'location_id', 'source_type']);
        });

        Schema::create('business_assessments', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('location_id')->constrained()->cascadeOnDelete();
            $table->string('trigger')->default('initial');
            $table->string('dedupe_key')->unique();
            $table->string('status')->default('queued');
            $table->string('provider')->nullable();
            $table->string('model')->nullable();
            $table->foreignId('ai_brain_prompt_id')->nullable()->constrained('ai_brain_prompts')->nullOnDelete();
            $table->unsignedInteger('prompt_version')->nullable();
            $table->foreignId('ai_knowledge_version_id')->nullable()->constrained('ai_knowledge_versions')->nullOnDelete();
            $table->unsignedInteger('knowledge_version')->nullable();
            $table->foreignId('ai_cost_reservation_id')->nullable()->constrained('ai_cost_reservations')->nullOnDelete();
            $table->json('source_snapshot')->nullable();
            $table->json('findings')->nullable();
            $table->json('opportunities')->nullable();
            $table->text('summary')->nullable();
            $table->decimal('estimated_cost_usd', 12, 6)->nullable();
            $table->decimal('actual_cost_usd', 12, 6)->nullable();
            $table->string('cost_basis')->nullable();
            $table->unsignedBigInteger('input_tokens')->nullable();
            $table->unsignedBigInteger('output_tokens')->nullable();
            $table->string('error_category')->nullable();
            $table->text('error_message')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['location_id', 'created_at']);
            $table->index(['status', 'created_at']);
        });

        Schema::create('business_growth_plans', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('location_id')->constrained()->cascadeOnDelete();
            $table->foreignId('business_assessment_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('version');
            $table->string('status')->default('draft');
            $table->text('summary');
            $table->json('business_understanding');
            $table->json('working_signals')->nullable();
            $table->json('attention_items')->nullable();
            $table->json('opportunities')->nullable();
            $table->json('next_action')->nullable();
            $table->json('evidence')->nullable();
            $table->boolean('needs_customer_input')->default(false);
            $table->timestamp('activated_at')->nullable();
            $table->timestamp('superseded_at')->nullable();
            $table->timestamps();

            $table->unique(['location_id', 'version']);
            $table->index(['location_id', 'status']);
        });

        Schema::create('business_actions', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('location_id')->constrained()->cascadeOnDelete();
            $table->foreignId('business_growth_plan_id')->constrained()->cascadeOnDelete();
            $table->string('registry_key');
            $table->string('title');
            $table->text('purpose');
            $table->string('status')->default('proposed');
            $table->unsignedInteger('priority')->default(50);
            $table->string('risk_level');
            $table->string('approval_requirement');
            $table->string('allowed_operation');
            $table->json('required_facts')->nullable();
            $table->json('evidence')->nullable();
            $table->text('expected_result');
            $table->json('completion_criteria')->nullable();
            $table->json('failure_handling')->nullable();
            $table->string('dedupe_key')->unique();
            $table->timestamps();

            $table->index(['location_id', 'status', 'priority']);
        });

        Schema::create('business_requests', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('location_id')->constrained()->cascadeOnDelete();
            $table->foreignId('business_growth_plan_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('business_action_id')->nullable()->constrained()->nullOnDelete();
            $table->string('request_type');
            $table->string('status')->default('pending');
            $table->text('reason');
            $table->json('requested_information');
            $table->string('risk_level')->default('low');
            $table->string('dedupe_key')->unique();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->foreignId('completed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->json('response')->nullable();
            $table->timestamps();

            $table->index(['location_id', 'status', 'expires_at']);
        });

        Schema::create('business_request_recipients', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('business_request_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('delivery_status')->default('pending');
            $table->timestamp('delivered_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->unique(['business_request_id', 'user_id']);
        });

        Schema::create('business_manager_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('location_id')->constrained()->cascadeOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('event');
            $table->nullableMorphs('subject');
            $table->json('data')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['location_id', 'created_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('business_manager_events');
        Schema::dropIfExists('business_request_recipients');
        Schema::dropIfExists('business_requests');
        Schema::dropIfExists('business_actions');
        Schema::dropIfExists('business_growth_plans');
        Schema::dropIfExists('business_assessments');
        Schema::dropIfExists('business_facts');
        Schema::dropIfExists('business_ai_states');
    }
};
