<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('ai_executions')
            ->where('cost_basis', 'worst_case_after_paid_failure_without_provider_usage')
            ->where('status', 'failed')
            ->update([
                'cost_basis' => 'failed_no_usage_unknown',
                'estimated_cost' => null,
            ]);
    }

    public function down(): void
    {
        DB::table('ai_executions')
            ->where('cost_basis', 'failed_no_usage_unknown')
            ->where('status', 'failed')
            ->update(['cost_basis' => 'worst_case_after_paid_failure_without_provider_usage']);
    }
};
