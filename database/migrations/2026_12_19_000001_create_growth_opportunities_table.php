<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('growth_opportunities', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('tenant_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('location_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('prospect_report_id')->nullable()->constrained()->nullOnDelete();
            $table->string('business_key');
            $table->string('opportunity_key');
            $table->string('type');
            $table->string('offering')->nullable();
            $table->json('keyword_cluster')->nullable();
            $table->string('title');
            $table->text('summary');
            $table->text('why_it_matters')->nullable();
            $table->json('evidence');
            $table->decimal('score', 6, 2)->default(0);
            $table->json('score_breakdown');
            $table->unsignedTinyInteger('confidence')->default(0);
            $table->string('priority');
            $table->text('recommended_improvement')->nullable();
            $table->string('owner_involvement')->nullable();
            $table->json('future_action')->nullable();
            $table->json('success_measurement')->nullable();
            $table->string('lifecycle_state')->default('detected');
            $table->timestamp('detected_at');
            $table->timestamp('evidence_freshness_at')->nullable();
            $table->timestamp('superseded_at')->nullable();
            $table->timestamps();

            $table->unique(['business_key', 'opportunity_key']);
            $table->index(['business_key', 'lifecycle_state']);
            $table->index(['tenant_id', 'location_id', 'priority']);
            $table->index('prospect_report_id');
        });

        Schema::create('growth_opportunity_decisions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('location_id')->nullable()->constrained()->nullOnDelete();
            $table->string('team_id', 128)->nullable();
            $table->string('scope_key', 64);
            $table->string('business_key', 64);
            $table->string('subject_type', 32);
            $table->string('subject_key', 128);
            $table->string('decision');
            $table->string('availability')->nullable();
            $table->text('note')->nullable();
            $table->timestamp('decided_at');
            $table->timestamp('follow_up_after')->nullable();
            $table->timestamp('corrected_at')->nullable();
            $table->timestamp('superseded_at')->nullable();
            $table->timestamps();

            $table->unique(['scope_key', 'business_key', 'subject_type', 'subject_key'], 'god_scope_subject_unique');
            $table->index(['business_key', 'subject_type', 'subject_key', 'decision'], 'god_subject_lookup');
            $table->index(['scope_key', 'follow_up_after'], 'god_followup_lookup');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('growth_opportunity_decisions');
        Schema::dropIfExists('growth_opportunities');
    }
};
