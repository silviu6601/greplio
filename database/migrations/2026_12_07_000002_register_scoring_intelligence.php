<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('ai_brain_features')->updateOrInsert(
            ['key' => 'scoring_intelligence'],
            [
                'name' => 'Profile readiness scoring',
                'description' => 'Deterministic, explainable profile-readiness scoring derived from validated audit evidence.',
                'status' => 'foundation',
                'implementation_status' => 'implemented',
                'research_status' => 'idle',
                'owner' => 'Greplio Platform',
                'sort' => 35,
                'research_objectives' => json_encode(['Research how to explain profile readiness without presenting it as a Google ranking score.']),
                'research_schedule' => 'weekly',
                'research_enabled' => true,
                'research_cost_limit' => 5.0,
                'safety_requirements' => 'Never present the score as an official Google ranking score. Unknown evidence must not be penalised.',
                'created_at' => now(),
                'updated_at' => now(),
            ],
        );
    }

    public function down(): void
    {
        DB::table('ai_brain_features')->where('key', 'scoring_intelligence')->delete();
    }
};
