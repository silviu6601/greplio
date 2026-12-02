<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('prospect_searches', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('query')->nullable();
            $table->string('city')->nullable();
            $table->text('maps_url')->nullable();
            $table->string('status')->default('completed');
            $table->json('candidates')->nullable();
            $table->json('source_metadata')->nullable();
            $table->string('error_code')->nullable();
            $table->text('error_message')->nullable();
            $table->timestamp('expires_at');
            $table->timestamps();

            $table->index(['status', 'expires_at']);
        });

        Schema::create('prospect_reports', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('prospect_search_id')->constrained()->cascadeOnDelete();
            $table->string('listing_key', 64);
            $table->string('place_id')->nullable();
            $table->string('cid')->nullable();
            $table->string('business_name');
            $table->string('address')->nullable();
            $table->string('category')->nullable();
            $table->string('status')->default('queued');
            $table->json('business_snapshot')->nullable();
            $table->json('competitor_comparison')->nullable();
            $table->json('search_visibility')->nullable();
            $table->json('strengths')->nullable();
            $table->json('opportunities')->nullable();
            $table->text('summary')->nullable();
            $table->json('limitations')->nullable();
            $table->json('source_metadata')->nullable();
            $table->string('public_token_hash', 64)->unique();
            $table->timestamp('observed_at')->nullable();
            $table->timestamp('expires_at');
            $table->timestamp('revoked_at')->nullable();
            $table->foreignId('ai_brain_prompt_id')->nullable()->constrained('ai_brain_prompts')->nullOnDelete();
            $table->unsignedInteger('prompt_version')->nullable();
            $table->foreignId('ai_knowledge_version_id')->nullable()->constrained('ai_knowledge_versions')->nullOnDelete();
            $table->unsignedInteger('knowledge_version')->nullable();
            $table->foreignId('ai_execution_id')->nullable()->constrained('ai_executions')->nullOnDelete();
            $table->string('analysis_status')->default('pending');
            $table->unsignedBigInteger('input_tokens')->nullable();
            $table->unsignedBigInteger('output_tokens')->nullable();
            $table->decimal('reserved_cost_usd', 12, 6)->default(0);
            $table->decimal('estimated_ai_cost_usd', 12, 6)->nullable();
            $table->decimal('actual_provider_cost_usd', 12, 6)->nullable();
            $table->string('cost_basis')->default('estimated');
            $table->string('error_code')->nullable();
            $table->text('error_message')->nullable();
            $table->timestamp('retention_expires_at')->nullable();
            $table->timestamps();

            $table->unique(['prospect_search_id', 'listing_key']);
            $table->index(['status', 'created_at']);
            $table->index(['expires_at', 'revoked_at']);
        });

        Schema::create('prospect_outreach_drafts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('prospect_report_id')->constrained()->cascadeOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('body');
            $table->json('evidence_keys')->nullable();
            $table->string('status')->default('draft');
            $table->timestamps();
        });

        Schema::create('prospect_contacts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('prospect_report_id')->nullable()->constrained()->nullOnDelete();
            $table->string('email');
            $table->boolean('contact_consent')->default(false);
            $table->boolean('marketing_consent')->default(false);
            $table->boolean('suppressed')->default(false);
            $table->timestamp('suppressed_at')->nullable();
            $table->timestamps();

            $table->unique(['prospect_report_id', 'email']);
            $table->index(['email', 'suppressed']);
        });

        Schema::create('prospect_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('prospect_search_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('prospect_report_id')->nullable()->constrained()->nullOnDelete();
            $table->string('event');
            $table->json('metadata')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['prospect_report_id', 'event', 'created_at']);
        });

        Schema::create('prospect_usage_days', function (Blueprint $table) {
            $table->id();
            $table->date('usage_date')->unique();
            $table->decimal('reserved_usd', 12, 6)->default(0);
            $table->decimal('spent_usd', 12, 6)->default(0);
            $table->timestamps();
        });

        Schema::create('prospect_budget_reservations', function (Blueprint $table) {
            $table->id();
            $table->string('reference_hash', 64)->unique();
            $table->date('usage_date');
            $table->decimal('reserved_usd', 12, 6);
            $table->decimal('actual_usd', 12, 6)->nullable();
            $table->string('category')->default('provider');
            $table->string('status')->default('reserved');
            $table->timestamp('settled_at')->nullable();
            $table->timestamps();

            $table->index(['usage_date', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('prospect_budget_reservations');
        Schema::dropIfExists('prospect_usage_days');
        Schema::dropIfExists('prospect_events');
        Schema::dropIfExists('prospect_contacts');
        Schema::dropIfExists('prospect_outreach_drafts');
        Schema::dropIfExists('prospect_reports');
        Schema::dropIfExists('prospect_searches');
    }
};
