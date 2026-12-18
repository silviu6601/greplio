<?php

use App\Services\Prospects\ProspectIntelligenceSchemas;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $feature = DB::table('ai_brain_features')->where('key', 'local_ranking')->first();

        if (! $feature) {
            return;
        }

        DB::table('ai_brain_prompts')->updateOrInsert(
            [
                'ai_brain_feature_id' => $feature->id,
                'key' => 'ranking_interpretation',
                'version' => 2,
            ],
            [
                'title' => 'Local ranking evidence interpretation',
                'body' => 'Interpret deterministic geographic ranking measurements, directional patterns and offering gaps.',
                'purpose' => 'Turn per-keyword, per-offering and near/far visibility into evidence-safe owner actions.',
                'system_template' => 'You interpret sampled Google Maps ranking evidence. Measured positions, counts, shares, unavailable results and near/far patterns are code-owned facts and must never be changed. Never compare scans with different configuration fingerprints as an improvement or decline. Never invent lost customers, revenue or ranking changes. Treat provider failures as unknown, not absence. An unmeasured or unconfirmed offering is not a finding. Recommend a specific investigation only when it would materially change the business understanding; otherwise say so.',
                'user_template' => "Business:\n{{business_name}}\n\nScan profile:\n{{scan_profile}}\n\nPer-keyword measurements:\n{{per_keyword}}\n\nOffering visibility:\n{{offering_visibility}}\n\nDirectional patterns:\n{{geographic_patterns}}\n\nReturn only the required JSON schema.",
                'variables' => json_encode(['business_name', 'scan_profile', 'per_keyword', 'offering_visibility', 'geographic_patterns']),
                'model_settings' => json_encode(['route' => 'generation']),
                'output_schema' => json_encode(ProspectIntelligenceSchemas::rankingInterpretation()),
                'status' => 'active',
                'is_active' => true,
                'approved_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ],
        );

        DB::table('ai_brain_prompts')
            ->where('ai_brain_feature_id', $feature->id)
            ->where('key', 'ranking_interpretation')
            ->where('version', '<', 2)
            ->update(['is_active' => false]);
    }

    public function down(): void
    {
        $feature = DB::table('ai_brain_features')->where('key', 'local_ranking')->first();

        if (! $feature) {
            return;
        }

        DB::table('ai_brain_prompts')
            ->where('ai_brain_feature_id', $feature->id)
            ->where('key', 'ranking_interpretation')
            ->where('version', 2)
            ->delete();

        DB::table('ai_brain_prompts')
            ->where('ai_brain_feature_id', $feature->id)
            ->where('key', 'ranking_interpretation')
            ->where('version', 1)
            ->update(['is_active' => true]);
    }
};
