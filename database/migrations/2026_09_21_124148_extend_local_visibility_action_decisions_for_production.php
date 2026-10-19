<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Step 31D — the canonical production customer decision.
     *
     * One row per location (the Step 31C table), extended in place: the row now
     * carries everything the customer surface renders, the authorized target,
     * and the verification lifecycle. Nothing is duplicated into a second
     * manager table.
     */
    public function up(): void
    {
        Schema::table('local_visibility_action_decisions', function (Blueprint $table): void {
            $table->string('customer_status')->nullable()->after('capability');
            $table->string('customer_title')->nullable()->after('customer_status');
            $table->text('customer_reason')->nullable()->after('customer_title');
            $table->text('secondary_greplio_status')->nullable()->after('customer_reason');
            $table->string('candidate_action_type')->nullable()->after('secondary_greplio_status');
            $table->string('authorized_action_type')->nullable()->after('candidate_action_type');
            $table->string('action_relevance_status')->nullable()->after('authorized_action_type');
            $table->text('action_relevance_reason')->nullable()->after('action_relevance_status');
            $table->json('action_evidence_refs')->nullable()->after('action_relevance_reason');
            $table->text('playbook_basis')->nullable()->after('action_evidence_refs');
            $table->string('target_type')->nullable()->after('playbook_basis');
            $table->string('target_id')->nullable()->after('target_type');
            $table->text('cta_url')->nullable()->after('target_id');
            $table->json('verification_plan')->nullable()->after('cta_url');
            $table->json('baseline_snapshot')->nullable()->after('verification_plan');
            $table->string('lifecycle_state')->nullable()->after('baseline_snapshot');
            $table->timestamp('superseded_at')->nullable()->after('lifecycle_state');
            $table->timestamp('action_completed_at')->nullable()->after('superseded_at');
            $table->timestamp('verification_started_at')->nullable()->after('action_completed_at');
            $table->json('verification_result')->nullable()->after('verification_started_at');
            $table->timestamp('verified_at')->nullable()->after('verification_result');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('local_visibility_action_decisions', function (Blueprint $table): void {
            $table->dropColumn([
                'customer_status',
                'customer_title',
                'customer_reason',
                'secondary_greplio_status',
                'candidate_action_type',
                'authorized_action_type',
                'action_relevance_status',
                'action_relevance_reason',
                'action_evidence_refs',
                'playbook_basis',
                'target_type',
                'target_id',
                'cta_url',
                'verification_plan',
                'baseline_snapshot',
                'lifecycle_state',
                'superseded_at',
                'action_completed_at',
                'verification_started_at',
                'verification_result',
                'verified_at',
            ]);
        });
    }
};
