<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Step 32C.1 — the Manager's written reasoning is a paragraph, not a label.
 *
 * reason_summary was already TEXT; customer_message, suggested_campaign_goal and
 * confidence_basis were VARCHAR(255) and truncated real model output (caught by
 * running the manager against the real tenant).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('review_growth_analyses')) {
            return;
        }

        foreach (['customer_message', 'suggested_campaign_goal', 'confidence_basis'] as $column) {
            if (Schema::hasColumn('review_growth_analyses', $column)) {
                DB::statement("ALTER TABLE `review_growth_analyses` MODIFY `{$column}` TEXT NULL");
            }
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('review_growth_analyses')) {
            return;
        }

        foreach (['customer_message', 'suggested_campaign_goal', 'confidence_basis'] as $column) {
            if (Schema::hasColumn('review_growth_analyses', $column)) {
                DB::statement("ALTER TABLE `review_growth_analyses` MODIFY `{$column}` VARCHAR(255) NULL");
            }
        }
    }
};
