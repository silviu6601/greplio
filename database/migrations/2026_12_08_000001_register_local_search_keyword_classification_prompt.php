<?php

use App\Services\Prospects\ProspectIntelligenceSchemas;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $featureId = DB::table('ai_brain_features')->where('key', 'local_search')->value('id');

        if ($featureId === null) {
            $featureId = DB::table('ai_brain_features')->insertGetId([
                'key' => 'local_search',
                'name' => 'Local search',
                'description' => 'Local search measurement, keyword interpretation and honest uncertainty.',
                'status' => 'planned',
                'implementation_status' => 'planned',
                'research_status' => 'idle',
                'research_enabled' => true,
                'research_cost_limit' => 0.50,
                'evaluation_status' => 'not_evaluated',
                'owner' => 'Greplio Platform',
                'sort' => 100,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        DB::table('ai_brain_prompts')->updateOrInsert(
            [
                'ai_brain_feature_id' => $featureId,
                'key' => 'keyword_classification',
                'version' => 1,
            ],
            [
                'title' => 'Business-specific keyword relevance classification',
                'body' => 'Classify keyword candidates for business relevance and commercial usefulness.',
                'purpose' => 'Separate genuinely relevant local commercial searches from brand, product, employment, navigational and unrelated terms.',
                'system_template' => 'You are Greplio keyword intelligence. Classify each keyword candidate against the verified business evidence only. Never invent demand, services or customer intent. An "acquisition" keyword is only one that a real customer of THIS specific business would type while looking to buy or visit that exact offering. Reject as "competitor_brand" any term naming another company, insurance carrier, chain or marketplace even if it shares a category word. Reject as "product" any term for an item a customer would buy online instead of visiting (appliances, machines, equipment, parts, supplies). Reject as "unrelated" anything not tied to this business\'s verified services or local market. When the evidence is not strong enough to claim direct relevance, use "candidate_service" with requires_confirmation=true rather than "acquisition". Return only the required JSON schema.',
                'user_template' => "Business:\n{{business}}\n\nLocality:\n{{locality}}\n\nCountry:\n{{country}}\n\nLanguage:\n{{language}}\n\nKeyword candidates:\n{{candidates}}\n\nFor each candidate choose exactly one classification: acquisition (a customer actively looking for this business's offering), informational (a useful question worth answering with content), own_brand (contains this business's own name), competitor_brand (contains a competing brand, insurer, chain or marketplace name), product (an item a customer would buy online instead of visiting), employment (job seeking), navigational (login/app/brand destination), unrelated, or candidate_service (a plausible service the business may offer but that is not yet verified). Set relevance to relevant only for clearly supported acquisition and informational terms, candidate for candidate_service, and irrelevant for everything else. Explain why each relevant term matters to this specific business and list the business facts that support it. Prefer under-claiming over over-claiming.",
                'variables' => json_encode(['business', 'locality', 'country', 'language', 'candidates']),
                'model_settings' => json_encode(['route' => 'generation']),
                'output_schema' => json_encode(ProspectIntelligenceSchemas::keywordClassification()),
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
        $feature = DB::table('ai_brain_features')->where('key', 'local_search')->first();

        if (! $feature) {
            return;
        }

        DB::table('ai_brain_prompts')
            ->where('ai_brain_feature_id', $feature->id)
            ->where('key', 'keyword_classification')
            ->delete();
    }
};
