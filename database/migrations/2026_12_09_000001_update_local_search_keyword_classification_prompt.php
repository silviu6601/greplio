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
            return;
        }

        DB::table('ai_brain_prompts')->updateOrInsert(
            [
                'ai_brain_feature_id' => $featureId,
                'key' => 'keyword_classification',
                'version' => 2,
            ],
            [
                'title' => 'Business-specific keyword relevance classification (stable IDs)',
                'body' => 'Classify every keyword candidate by business relevance using stable candidate IDs.',
                'purpose' => 'Separate genuinely relevant local commercial searches from brand, product, supplier, employment, training, community and unrelated terms.',
                'system_template' => 'You are Greplio keyword intelligence. Classify every supplied candidate using its stable id, based only on the verified business evidence. Never invent demand, services or customer intent. An "acquisition" keyword is one a real customer of THIS specific business would type while actively looking to buy or visit that exact offering. Reject as "competitor_brand" any term naming another company, chain, insurer or marketplace even if it shares a category word. Reject as "product" any term for an item a customer would buy online instead of visiting (appliances, machines, equipment, parts, supplies). Reject supplier, wholesale, apprenticeship, training, certification, reddit, forum, login and employment searches. When the evidence is too weak to claim direct relevance, use "candidate_service" with requires_confirmation=true instead of "acquisition". Return one classification object per candidate id, with no duplicate or invented ids. Prefer under-claiming over over-claiming.',
                'user_template' => "Business:\n{{business}}\n\nLocality:\n{{locality}}\n\nCountry:\n{{country}}\n\nLanguage:\n{{language}}\n\nKeyword candidates:\n{{candidates}}\n\nReturn exactly one classification for each candidate id. Classifications: acquisition (a customer actively looking for this business's offering), informational (a useful question worth answering with content), own_brand (contains this business's own name), competitor_brand (a competing brand, chain, insurer or marketplace), product (an item bought online instead of visiting), employment (job or training seeking), navigational (login/app/community destination), unrelated, or candidate_service (a plausible service not yet verified). Set relevance to relevant only for clearly supported acquisition and informational terms, candidate for candidate_service, and irrelevant otherwise. Explain why each relevant term matters and list the business facts that support it.",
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
            ->where('version', 2)
            ->delete();
    }
};
