<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // A paid failure without provider usage is an unknown cost, never the worst-case
        // reservation. Reclassify those rows so they no longer count as expenditure.
        DB::table('ai_cost_reservations')
            ->where('cost_basis', 'worst_case_after_paid_failure_without_provider_usage')
            ->where('status', 'failed')
            ->update([
                'cost_basis' => 'failed_no_usage_unknown',
                'estimated_cost_usd' => null,
            ]);

        $this->reconcileResearchTotals();
    }

    public function down(): void
    {
        DB::table('ai_cost_reservations')
            ->where('cost_basis', 'failed_no_usage_unknown')
            ->where('status', 'failed')
            ->update([
                'cost_basis' => 'worst_case_after_paid_failure_without_provider_usage',
            ]);

        // Restore the reserved value as the legacy estimate for those rows.
        DB::statement(<<<'SQL'
            UPDATE ai_cost_reservations
            SET estimated_cost_usd = reserved_cost_usd
            WHERE cost_basis = 'worst_case_after_paid_failure_without_provider_usage'
              AND status = 'failed'
            SQL);

        $this->reconcileResearchTotals();
    }

    private function reconcileResearchTotals(): void
    {
        foreach (DB::table('ai_brain_features')->whereNotNull('research_cost_limit')->pluck('id') as $featureId) {
            $settled = (float) DB::table('ai_cost_reservations')
                ->where('ai_brain_feature_id', $featureId)
                ->where('operation', 'research')
                ->where('status', 'settled')
                ->sum('estimated_cost_usd');
            $legacy = (float) DB::table('ai_research_runs')
                ->where('ai_brain_feature_id', $featureId)
                ->whereNull('ai_cost_reservation_id')
                ->sum('estimated_cost');

            DB::table('ai_brain_features')
                ->where('id', $featureId)
                ->update(['research_cost_total' => round($settled + $legacy, 6)]);
        }
    }
};
