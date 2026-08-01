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
        Schema::table('review_reply_drafts', function (Blueprint $table) {
            if (! Schema::hasColumn('review_reply_drafts', 'review_analysis_result_id')) {
                $table->foreignId('review_analysis_result_id')->nullable()->after('review_id')->constrained()->nullOnDelete();
            }
            if (! Schema::hasColumn('review_reply_drafts', 'review_risk_alert_id')) {
                $table->foreignId('review_risk_alert_id')->nullable()->after('review_analysis_result_id')->constrained()->nullOnDelete();
            }
            if (! Schema::hasColumn('review_reply_drafts', 'source')) {
                $table->string('source')->default('rule_based_v1')->after('generator_slug');
            }
            if (! Schema::hasColumn('review_reply_drafts', 'tone')) {
                $table->string('tone')->nullable()->after('source');
            }
            if (! Schema::hasColumn('review_reply_drafts', 'language')) {
                $table->string('language')->nullable()->after('tone');
            }
            if (! Schema::hasColumn('review_reply_drafts', 'risk_level')) {
                $table->string('risk_level')->nullable()->after('language')->index();
            }
            if (! Schema::hasColumn('review_reply_drafts', 'sentiment')) {
                $table->string('sentiment')->nullable()->after('risk_level')->index();
            }
            if (! Schema::hasColumn('review_reply_drafts', 'reply_strategy')) {
                $table->string('reply_strategy')->nullable()->after('sentiment')->index();
            }
            if (! Schema::hasColumn('review_reply_drafts', 'requires_approval')) {
                $table->boolean('requires_approval')->default(true)->after('reply_strategy')->index();
            }

            $table->index('review_analysis_result_id');
            $table->index('review_risk_alert_id');
            $table->index('approved_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('review_reply_drafts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('review_analysis_result_id');
            $table->dropConstrainedForeignId('review_risk_alert_id');
            $table->dropColumn([
                'source',
                'tone',
                'language',
                'risk_level',
                'sentiment',
                'reply_strategy',
                'requires_approval',
            ]);
        });
    }
};
