<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Step 32C.1 — persist the two independent concepts explicitly:
 *
 *  opportunity_decision — does the reputation evidence warrant asking genuine
 *                         customers for honest feedback? (AI layer)
 *  execution_state      — what can Greplio/customer do about it right now?
 *                         (deterministic layer, no AI)
 *
 * Shadow-only table; production campaign/sending behaviour is untouched.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('review_growth_analyses')) {
            return;
        }

        Schema::table('review_growth_analyses', function (Blueprint $table): void {
            if (! Schema::hasColumn('review_growth_analyses', 'opportunity_decision')) {
                $table->string('opportunity_decision')->nullable()->after('decision');
            }

            if (! Schema::hasColumn('review_growth_analyses', 'execution_state')) {
                $table->string('execution_state')->nullable()->after('opportunity_decision');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('review_growth_analyses')) {
            return;
        }

        Schema::table('review_growth_analyses', function (Blueprint $table): void {
            foreach (['execution_state', 'opportunity_decision'] as $column) {
                if (Schema::hasColumn('review_growth_analyses', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
