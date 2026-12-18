<?php

use App\Services\Prospects\ProspectIntelligenceSchemas;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('prospect_reports', function (Blueprint $table): void {
            $table->json('competitor_intelligence')->nullable()->after('competitor_comparison');
        });

        $featureId = DB::table('ai_brain_features')->insertGetId([
            'key' => 'competitor_intelligence',
            'name' => 'Competitor and Service Gap Intelligence',
            'description' => 'Identify direct, service-specific and search-result competitors from sampled Maps evidence, compare verified offerings and recommend evidence-safe investigations.',
            'status' => 'planned',
            'implementation_status' => 'implemented',
            'research_status' => 'idle',
            'research_enabled' => true,
            'research_cost_limit' => 0.50,
            'evaluation_status' => 'not_evaluated',
            'owner' => 'Greplio Platform',
            'sort' => 116,
            'research_objectives' => json_encode([
                'Distinguish direct, service-specific and search-result competitors using measured overlap, offering overlap and market.',
                'Discover service and profile gaps without inferring ranking causation.',
            ]),
            'research_schedule' => 'weekly',
            'approved_sources' => json_encode([
                'https://developers.google.com/maps/documentation/places/web-service/overview',
                'https://docs.dataforseo.com/v3/serp/google/maps/live/advanced/',
                'https://docs.dataforseo.com/v3/business_data/google/my_business_info/live/',
            ]),
            'safety_requirements' => 'AI interpretation never changes measured competitors, counts, shares or relationships. No correlation is presented as ranking causation and no competitor content is copied.',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('ai_brain_prompts')->updateOrInsert(
            [
                'ai_brain_feature_id' => $featureId,
                'key' => 'competitor_interpretation',
                'version' => 1,
            ],
            [
                'title' => 'Competitor and service gap interpretation',
                'body' => 'Interpret deterministic competitor classifications and sampled per-offering visibility gaps.',
                'purpose' => 'Explain what the sampled competitor evidence means and recommend concrete investigations without claiming ranking causes.',
                'system_template' => 'You interpret deterministic competitor evidence. Observed competitor names, categories, relationships, counts, shares and sampled searches are code-owned facts and must never be changed. Distinguish same-category businesses, related-category businesses and search-result appearances. Never copy competitor services, categories or content. Never present a correlation as the cause of a ranking difference. Recommend an investigation only when it would materially change the business understanding.',
                'user_template' => "Business:\n{{business_name}}\n\nDirect competitors:\n{{direct_competitors}}\n\nService-specific competitors:\n{{service_specific_competitors}}\n\nSearch-result competitors:\n{{search_result_competitors}}\n\nService gaps:\n{{service_gaps}}\n\nMeasurement basis:\n{{measurement_basis}}\n\nReturn only the required JSON schema.",
                'variables' => json_encode(['business_name', 'direct_competitors', 'service_specific_competitors', 'search_result_competitors', 'service_gaps', 'measurement_basis']),
                'model_settings' => json_encode(['route' => 'generation']),
                'output_schema' => json_encode(ProspectIntelligenceSchemas::competitorInterpretation()),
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
        $feature = DB::table('ai_brain_features')->where('key', 'competitor_intelligence')->first();

        if ($feature) {
            DB::table('ai_brain_prompts')
                ->where('ai_brain_feature_id', $feature->id)
                ->where('key', 'competitor_interpretation')
                ->delete();
            DB::table('ai_brain_features')->where('id', $feature->id)->delete();
        }

        Schema::table('prospect_reports', function (Blueprint $table): void {
            $table->dropColumn('competitor_intelligence');
        });
    }
};
