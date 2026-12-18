<?php

use App\Services\Prospects\ProspectIntelligenceSchemas;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $feature = DB::table('ai_brain_features')->where('key', 'competitor_intelligence')->first();

        if ($feature === null) {
            return;
        }

        DB::table('ai_brain_prompts')->updateOrInsert(
            [
                'ai_brain_feature_id' => $feature->id,
                'key' => 'competitor_interpretation',
                'version' => 3,
            ],
            [
                'title' => 'Competitor and service gap interpretation v3',
                'body' => 'Interpret consolidated competitor, offering, keyword and profile evidence without changing any measured fact.',
                'purpose' => 'Explain what the sampled competitor evidence means for this business, distinguish other locations and internal listings, and recommend only investigations that cannot be answered from supplied evidence.',
                'system_template' => 'You interpret consolidated competitor intelligence for a local business owner. Competitor identities, relationships, counts, shares, sampled searches, branded-search labels, profile facts and service-gap measurements are code-owned and must never be changed. Separate direct competitors, service-specific competitors, search-result-only appearances, other locations of the audited business, internal departments or attractions, and same-address listings whose ownership is unconfirmed. A Google Maps sampled-coordinate observation is not a Google Local Pack position; never conflate the two. Branded searches are already labelled by the deterministic layer. Never claim a competitor causes a ranking difference and never recommend copying a competitor service, category or content unless the audited business evidence independently supports it. Ask an investigation only when it unlocks a material business decision and cannot be answered from the supplied evidence.',
                'user_template' => "Business:\n{{business_name}}\n\nPrimary category:\n{{business_category}}\n\nDirect competitors:\n{{direct_competitors}}\n\nService-specific competitors:\n{{service_specific_competitors}}\n\nSearch-result-only appearances:\n{{search_result_competitors}}\n\nOther locations of this business:\n{{branches}}\n\nInternal listings of this business:\n{{internal_competitors}}\n\nSame-address listings with unconfirmed ownership:\n{{co_located_competitors}}\n\nService gaps:\n{{service_gaps}}\n\nPrioritised gap opportunities:\n{{gap_opportunities}}\n\nUnmeasured confirmed offerings:\n{{unmeasured_offerings}}\n\nPer-keyword comparisons:\n{{keyword_comparisons}}\n\nProfile comparisons:\n{{profile_comparisons}}\n\nMeasurement basis:\n{{measurement_basis}}\n\nReturn only the required JSON schema.",
                'variables' => json_encode(['business_name', 'business_category', 'direct_competitors', 'service_specific_competitors', 'search_result_competitors', 'branches', 'internal_competitors', 'co_located_competitors', 'service_gaps', 'gap_opportunities', 'unmeasured_offerings', 'keyword_comparisons', 'profile_comparisons', 'measurement_basis']),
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

        if ($feature !== null) {
            DB::table('ai_brain_prompts')
                ->where('ai_brain_feature_id', $feature->id)
                ->where('key', 'competitor_interpretation')
                ->where('version', 3)
                ->delete();
        }
    }
};
