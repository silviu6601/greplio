<?php

use App\Services\Prospects\ProspectIntelligenceSchemas;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $featureId = DB::table('ai_brain_features')->insertGetId([
            'key' => 'local_ranking',
            'name' => 'Local Ranking Intelligence',
            'description' => 'Interpret sampled Google Maps ranking evidence without changing the deterministic measurements.',
            'status' => 'planned',
            'implementation_status' => 'implemented',
            'research_status' => 'idle',
            'research_enabled' => true,
            'research_cost_limit' => 0.50,
            'evaluation_status' => 'not_evaluated',
            'owner' => 'Greplio Platform',
            'sort' => 115,
            'research_objectives' => json_encode([
                'Distinguish Google Maps, Local Finder and local-pack measurement surfaces.',
                'Identify evidence-grounded ranking investigations without inventing revenue loss.',
            ]),
            'research_schedule' => 'weekly',
            'approved_sources' => json_encode([
                'https://developers.google.com/maps/documentation/places/web-service/overview',
                'https://support.google.com/business/answer/7091',
            ]),
            'safety_requirements' => 'AI interpretation never changes measured positions or counts. No ranking or revenue promise.',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('ai_brain_prompts')->updateOrInsert(
            [
                'ai_brain_feature_id' => $featureId,
                'key' => 'ranking_interpretation',
                'version' => 1,
            ],
            [
                'title' => 'Local ranking evidence interpretation',
                'body' => 'Interpret deterministic geographic ranking measurements and propose investigations only.',
                'purpose' => 'Turn per-keyword and per-offering visibility into useful, evidence-safe next steps.',
                'system_template' => 'You interpret sampled Google Maps ranking evidence. Use only the supplied measured facts. Never change a measured position, count, share or unavailable result. Never invent lost customers or revenue. Treat provider failures as unknown, not absence. Recommend a specific investigation only when it would materially change the business understanding.',
                'user_template' => "Business:\n{{business_name}}\n\nScan profile:\n{{scan_profile}}\n\nPer-keyword measurements:\n{{per_keyword}}\n\nOffering visibility:\n{{offering_visibility}}\n\nReturn only the required JSON schema.",
                'variables' => json_encode(['business_name', 'scan_profile', 'per_keyword', 'offering_visibility']),
                'model_settings' => json_encode(['route' => 'generation']),
                'output_schema' => json_encode(ProspectIntelligenceSchemas::rankingInterpretation()),
                'status' => 'active',
                'is_active' => true,
                'approved_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ],
        );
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
            ->delete();

        DB::table('ai_brain_features')->where('key', 'local_ranking')->delete();
    }
};
