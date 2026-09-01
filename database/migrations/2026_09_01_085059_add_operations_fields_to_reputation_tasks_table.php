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
        Schema::table('reputation_tasks', function (Blueprint $table) {
            $table->foreignId('business_issue_id')->nullable()->after('location_id')->constrained('business_issues')->nullOnDelete();
            $table->string('action_type')->nullable()->after('task_type');
            $table->timestamp('started_at')->nullable()->after('due_at');
            $table->string('completion_evidence_type')->nullable()->after('completion_note');
            $table->json('completion_evidence_metadata')->nullable()->after('completion_evidence_type');
            $table->string('prepared_by')->nullable()->after('source');
            $table->string('source_manager')->nullable()->after('prepared_by');
            $table->string('autonomy_correlation_id')->nullable()->after('source_manager');

            $table->index(['tenant_id', 'status', 'due_at'], 'rt_tenant_status_due');
            $table->index(['tenant_id', 'business_issue_id'], 'rt_tenant_issue');
            $table->index(['tenant_id', 'assigned_to_user_id', 'status'], 'rt_tenant_assignee_status');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('reputation_tasks', function (Blueprint $table) {
            $table->dropIndex('rt_tenant_status_due');
            $table->dropIndex('rt_tenant_issue');
            $table->dropIndex('rt_tenant_assignee_status');
            $table->dropConstrainedForeignId('business_issue_id');
            $table->dropColumn(['action_type', 'started_at', 'completion_evidence_type', 'completion_evidence_metadata', 'prepared_by', 'source_manager', 'autonomy_correlation_id']);
        });
    }
};
