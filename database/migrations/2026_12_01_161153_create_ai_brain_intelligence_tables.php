<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_brain_features', function (Blueprint $table) {
            $table->string('implementation_status')->default('planned')->after('status');
            $table->string('research_status')->default('idle')->after('implementation_status');
            $table->json('research_objectives')->nullable();
            $table->json('approved_sources')->nullable();
            $table->string('research_schedule')->default('weekly');
            $table->boolean('research_enabled')->default(true);
            $table->timestamp('last_successful_research_at')->nullable();
            $table->timestamp('next_research_at')->nullable();
            $table->decimal('research_cost_limit', 10, 4)->nullable();
            $table->decimal('research_cost_total', 12, 4)->default(0);
            $table->string('evaluation_status')->default('not_evaluated');
            $table->text('limitations')->nullable();
            $table->text('safety_requirements')->nullable();
        });

        Schema::table('ai_brain_prompts', function (Blueprint $table) {
            $table->string('purpose')->nullable();
            $table->longText('system_template')->nullable();
            $table->longText('user_template')->nullable();
            $table->json('variables')->nullable();
            $table->json('model_settings')->nullable();
            $table->json('output_schema')->nullable();
            $table->string('status')->default('draft');
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->string('checksum', 64)->nullable();
        });

        Schema::create('ai_research_runs', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('ai_brain_feature_id')->constrained()->cascadeOnDelete();
            $table->foreignId('ai_brain_prompt_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('trigger')->default('manual');
            $table->string('status')->default('queued');
            $table->boolean('grounded')->default(false);
            $table->string('provider')->nullable();
            $table->string('model')->nullable();
            $table->json('findings')->nullable();
            $table->text('summary')->nullable();
            $table->boolean('no_change')->default(false);
            $table->unsignedInteger('source_count')->default(0);
            $table->unsignedInteger('search_call_count')->default(0);
            $table->unsignedBigInteger('input_tokens')->nullable();
            $table->unsignedBigInteger('output_tokens')->nullable();
            $table->decimal('estimated_cost', 12, 6)->nullable();
            $table->decimal('actual_cost', 12, 6)->nullable();
            $table->string('error_category')->nullable();
            $table->text('error_message')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['ai_brain_feature_id', 'status', 'created_at']);
        });

        Schema::create('ai_research_sources', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ai_research_run_id')->constrained()->cascadeOnDelete();
            $table->text('url');
            $table->string('title')->nullable();
            $table->string('domain')->nullable();
            $table->date('published_at')->nullable();
            $table->timestamp('retrieved_at');
            $table->text('finding')->nullable();
            $table->string('evidence_strength')->default('moderate');
            $table->string('classification')->default('recommendation');
            $table->text('applicability')->nullable();
            $table->text('limitations')->nullable();
            $table->boolean('conflicting')->default(false);
            $table->timestamps();

            $table->index(['ai_research_run_id', 'domain']);
        });

        Schema::create('ai_knowledge_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ai_brain_feature_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('version');
            $table->string('status')->default('draft');
            $table->string('title');
            $table->text('summary')->nullable();
            $table->json('content');
            $table->json('source_references')->nullable();
            $table->foreignId('ai_research_run_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('activated_at')->nullable();
            $table->timestamp('superseded_at')->nullable();
            $table->string('checksum', 64);
            $table->timestamps();

            $table->unique(['ai_brain_feature_id', 'version']);
        });

        Schema::create('ai_improvement_proposals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ai_brain_feature_id')->constrained()->cascadeOnDelete();
            $table->foreignId('ai_research_run_id')->constrained()->cascadeOnDelete();
            $table->foreignId('ai_knowledge_version_id')->constrained()->cascadeOnDelete();
            $table->foreignId('ai_brain_prompt_id')->nullable()->constrained()->nullOnDelete();
            $table->string('status')->default('proposed');
            $table->text('rationale')->nullable();
            $table->json('proposed_changes')->nullable();
            $table->string('evaluation_status')->default('not_evaluated');
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('rejected_at')->nullable();
            $table->timestamp('activated_at')->nullable();
            $table->timestamps();
        });

        Schema::create('ai_evaluations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ai_brain_feature_id')->constrained()->cascadeOnDelete();
            $table->foreignId('ai_improvement_proposal_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('ai_brain_prompt_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('ai_knowledge_version_id')->nullable()->constrained()->nullOnDelete();
            $table->string('status')->default('queued');
            $table->boolean('passed')->nullable();
            $table->json('fixtures')->nullable();
            $table->json('deterministic_results')->nullable();
            $table->json('ai_results')->nullable();
            $table->text('summary')->nullable();
            $table->unsignedBigInteger('input_tokens')->nullable();
            $table->unsignedBigInteger('output_tokens')->nullable();
            $table->decimal('estimated_cost', 12, 6)->nullable();
            $table->decimal('actual_cost', 12, 6)->nullable();
            $table->foreignId('executed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('error_category')->nullable();
            $table->text('error_message')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });

        Schema::create('ai_executions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ai_brain_feature_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('ai_research_run_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('ai_evaluation_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('ai_brain_prompt_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('ai_knowledge_version_id')->nullable()->constrained()->nullOnDelete();
            $table->string('operation');
            $table->string('provider');
            $table->string('model');
            $table->string('status');
            $table->json('input_summary')->nullable();
            $table->json('output_summary')->nullable();
            $table->json('source_references')->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->unsignedBigInteger('input_tokens')->nullable();
            $table->unsignedBigInteger('output_tokens')->nullable();
            $table->decimal('estimated_cost', 12, 6)->nullable();
            $table->decimal('actual_cost', 12, 6)->nullable();
            $table->string('error_category')->nullable();
            $table->text('error_message')->nullable();
            $table->timestamp('created_at')->useCurrent();
        });

        Schema::create('ai_activation_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ai_brain_feature_id')->constrained()->cascadeOnDelete();
            $table->foreignId('ai_improvement_proposal_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('ai_knowledge_version_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('ai_brain_prompt_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('action');
            $table->unsignedInteger('previous_knowledge_version_id')->nullable();
            $table->unsignedInteger('previous_prompt_version_id')->nullable();
            $table->text('notes')->nullable();
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_activation_events');
        Schema::dropIfExists('ai_executions');
        Schema::dropIfExists('ai_evaluations');
        Schema::dropIfExists('ai_improvement_proposals');
        Schema::dropIfExists('ai_knowledge_versions');
        Schema::dropIfExists('ai_research_sources');
        Schema::dropIfExists('ai_research_runs');

        Schema::table('ai_brain_prompts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('approved_by');
            $table->dropColumn([
                'purpose',
                'system_template',
                'user_template',
                'variables',
                'model_settings',
                'output_schema',
                'status',
                'approved_at',
                'checksum',
            ]);
        });

        Schema::table('ai_brain_features', function (Blueprint $table) {
            $table->dropColumn([
                'implementation_status',
                'research_status',
                'research_objectives',
                'approved_sources',
                'research_schedule',
                'research_enabled',
                'last_successful_research_at',
                'next_research_at',
                'research_cost_limit',
                'research_cost_total',
                'evaluation_status',
                'limitations',
                'safety_requirements',
            ]);
        });
    }
};
