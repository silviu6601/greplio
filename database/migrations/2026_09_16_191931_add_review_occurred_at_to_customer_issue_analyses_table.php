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
        Schema::table('customer_issue_analyses', function (Blueprint $table) {
            /*
             * Step 26A.1 — the date the REVIEW happened, denormalized onto the
             * shadow row so recurrence windows are anchored on corpus time
             * instead of on when the analysis was executed. This is what makes
             * counts identical no matter which review is processed first.
             */
            $table->timestamp('review_occurred_at')->nullable()->after('analyzed_at');
            $table->index(['location_id', 'primary_issue_code', 'review_occurred_at'], 'customer_issue_analysis_corpus_window_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('customer_issue_analyses', function (Blueprint $table) {
            $table->dropIndex('customer_issue_analysis_corpus_window_index');
            $table->dropColumn('review_occurred_at');
        });
    }
};
