<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('business_ai_states', function (Blueprint $table) {
            $table->string('profile_guard_status')->default('idle')->after('profile_audit_status');
            $table->string('profile_guard_risk_level')->default('unknown')->after('profile_guard_status');
            $table->timestamp('last_profile_guard_at')->nullable()->after('last_profile_audit_at');
            $table->timestamp('next_profile_guard_at')->nullable()->after('next_profile_audit_at');
            $table->index(['status', 'next_profile_guard_at']);
        });

        Schema::create('profile_guard_scans', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('location_id')->constrained()->cascadeOnDelete();
            $table->foreignId('snapshot_id')->nullable()->constrained('profile_snapshots')->nullOnDelete();
            $table->foreignId('previous_snapshot_id')->nullable()->constrained('profile_snapshots')->nullOnDelete();
            $table->string('status')->default('queued');
            $table->string('risk_level')->default('unknown');
            $table->text('summary')->nullable();
            $table->json('findings')->nullable();
            $table->json('capability_matrix')->nullable();
            $table->string('source_hash', 64)->nullable();
            $table->foreignId('ai_brain_prompt_id')->nullable()->constrained('ai_brain_prompts')->nullOnDelete();
            $table->unsignedInteger('prompt_version')->nullable();
            $table->foreignId('ai_knowledge_version_id')->nullable()->constrained('ai_knowledge_versions')->nullOnDelete();
            $table->unsignedInteger('knowledge_version')->nullable();
            $table->foreignId('ai_execution_id')->nullable()->constrained('ai_executions')->nullOnDelete();
            $table->decimal('estimated_cost_usd', 12, 6)->default(0);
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

    public function down(): void
    {
        Schema::dropIfExists('profile_guard_scans');

        Schema::table('business_ai_states', function (Blueprint $table) {
            $table->dropIndex(['status', 'next_profile_guard_at']);
            $table->dropColumn([
                'profile_guard_status',
                'profile_guard_risk_level',
                'last_profile_guard_at',
                'next_profile_guard_at',
            ]);
        });
    }
};
