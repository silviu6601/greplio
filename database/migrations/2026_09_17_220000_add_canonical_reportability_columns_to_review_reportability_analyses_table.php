<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Step 27B — the canonical Reportability Intelligence decision, projected
     * onto the existing production row.
     *
     * The legacy columns stay exactly as they are (audit + rollback): the new
     * columns hold the vNext verdict, the exact official policy basis and its
     * provenance, so the customer-facing Reportable Reviews page reads ONE
     * classification at a time and can be switched back with config alone.
     */
    public function up(): void
    {
        Schema::table('review_reportability_analyses', function (Blueprint $table) {
            $table->string('decision_engine')->default('legacy')->after('analysis_version');
            $table->string('vnext_state')->nullable()->after('decision_engine');
            $table->string('vnext_verdict')->nullable()->after('vnext_state');
            $table->string('vnext_policy_category')->nullable()->after('vnext_verdict');
            $table->string('vnext_recommended_action')->nullable()->after('vnext_policy_category');
            $table->text('vnext_plain_reason')->nullable()->after('vnext_recommended_action');
            $table->text('vnext_customer_guidance')->nullable()->after('vnext_plain_reason');
            $table->json('vnext_evidence_from_review')->nullable()->after('vnext_customer_guidance');
            $table->json('vnext_missing_evidence')->nullable()->after('vnext_evidence_from_review');
            $table->boolean('vnext_sensitive')->default(false)->after('vnext_missing_evidence');
            $table->string('vnext_prompt_version')->nullable()->after('vnext_sensitive');
            $table->string('vnext_policy_pack_version')->nullable()->after('vnext_prompt_version');
            $table->string('vnext_policy_pack_hash', 64)->nullable()->after('vnext_policy_pack_version');
            $table->string('vnext_context_fingerprint', 64)->nullable()->after('vnext_policy_pack_hash');
            $table->string('vnext_provider')->nullable()->after('vnext_context_fingerprint');
            $table->string('vnext_model')->nullable()->after('vnext_provider');
            $table->string('vnext_failure_reason')->nullable()->after('vnext_model');
            $table->timestamp('vnext_analyzed_at')->nullable()->after('vnext_failure_reason');

            $table->index(['tenant_id', 'vnext_verdict'], 'review_reportability_vnext_verdict_index');
            $table->index(['tenant_id', 'vnext_state'], 'review_reportability_vnext_state_index');
        });
    }

    public function down(): void
    {
        Schema::table('review_reportability_analyses', function (Blueprint $table) {
            $table->dropIndex('review_reportability_vnext_verdict_index');
            $table->dropIndex('review_reportability_vnext_state_index');
            $table->dropColumn([
                'decision_engine',
                'vnext_state',
                'vnext_verdict',
                'vnext_policy_category',
                'vnext_recommended_action',
                'vnext_plain_reason',
                'vnext_customer_guidance',
                'vnext_evidence_from_review',
                'vnext_missing_evidence',
                'vnext_sensitive',
                'vnext_prompt_version',
                'vnext_policy_pack_version',
                'vnext_policy_pack_hash',
                'vnext_context_fingerprint',
                'vnext_provider',
                'vnext_model',
                'vnext_failure_reason',
                'vnext_analyzed_at',
            ]);
        });
    }
};
