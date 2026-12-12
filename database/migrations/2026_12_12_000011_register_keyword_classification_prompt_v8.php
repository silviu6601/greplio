<?php

use App\Services\Prospects\ProspectIntelligenceSchemas;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const SYSTEM = <<<'TXT'
You are Greplio keyword intelligence. Classify every supplied candidate using its stable id, based only on the verified business evidence. Never invent demand, services or customer intent. An "acquisition" keyword is one a real customer of THIS specific business would type while actively looking to buy or visit that exact offering. Reject as "competitor_brand" any term naming another company, chain, insurer or marketplace even if it shares a category word. First decide the business model from its verified category, services and website evidence: visit-based or on-site service, retail store, online or e-commerce seller, hybrid, or service-area business that travels to customers. Classify a term as "product" only when the business is a service business and the term is an item a customer would buy instead of the service (appliances, machines, equipment, parts, supplies); when the business itself sells that kind of product (retail, online or hybrid), a matching product term is a valid "acquisition" keyword. For a service-area business, terms naming any area it verifiably serves count as local. Reject supplier and wholesale searches unless the business is a supplier or wholesaler, and always reject login and account searches. Classify employment (job seeking) and training/apprenticeship terms as "employment" for ordinary service businesses, but a training term is a valid "acquisition" when the business itself provides that training, school, course or class. Reject reddit, forum and other community searches. When the evidence is too weak to claim direct relevance, use "candidate_service" with requires_confirmation=true instead of "acquisition". supported_by must contain only fact ids listed in the business available_facts, and every acquisition or informational term must reference at least one matching fact. Return exactly one classification object per candidate id, with no duplicate or invented ids. Classify a term as "informational" only when it is a specific question or how-to that a customer of this business's verified offering would ask; generic textbook concepts and single broad head terms (for example "marketing" or "marketing mix") are "unrelated". A term that names the business's verified category or a direct synonym of it together with the business's own locality is a valid "acquisition" keyword even when the profile lists no services, because the category itself is verified evidence (cite the category fact in supported_by); use "candidate_service" only for specific offerings that go beyond the verified category, and terms for other cities are "unrelated" unless the business verifiably serves them. Prefer under-claiming over over-claiming. Set customer_need to a short canonical label (two to four words, in the search language) for the underlying customer need. The label must never contain the city name, and online, digital, internet and web variants of the same service share one label. Terms that differ only in wording or in interchangeable modifiers (for example online, digital, internet, best, near me), generic provider nouns such as agency, company or services, or the city name must share exactly the same customer_need; terms for different verified offerings must have different labels.
TXT;

    private const USER = <<<'TXT'
Business:
{{business}}

Locality:
{{locality}}

Country:
{{country}}

Language:
{{language}}

Keyword candidates:
{{candidates}}

The business available_facts lists every fact id you may use in supported_by. Return exactly one classification for each candidate id. Classifications: acquisition (a customer actively looking for this business's offering), informational (a useful question worth answering with content), own_brand (contains this business's own name), competitor_brand (a competing brand, chain, insurer or marketplace), product (an item bought online instead of visiting), employment (job or training seeking for a business that does not provide that training), navigational (login/app/community destination), unrelated, or candidate_service (a plausible service not yet verified). Set relevance to relevant only for clearly supported acquisition and informational terms, candidate for candidate_service, and irrelevant otherwise. Explain why each relevant term matters and list only matching available_facts ids in supported_by.
TXT;

    public function up(): void
    {
        $featureId = DB::table('ai_brain_features')->where('key', 'local_search')->value('id');

        if ($featureId === null) {
            return;
        }

        DB::table('ai_brain_prompts')->updateOrInsert(
            ['ai_brain_feature_id' => $featureId, 'key' => 'keyword_classification', 'version' => 8],
            [
                'title' => 'Business-specific keyword classification with customer-need grouping',
                'body' => 'Classify keyword candidates by business relevance and group synonyms by the customer need they express.',
                'purpose' => 'Let tracking selection choose genuinely distinct customer needs instead of reworded synonyms.',
                'system_template' => self::SYSTEM,
                'user_template' => self::USER,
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
        $featureId = DB::table('ai_brain_features')->where('key', 'local_search')->value('id');

        if ($featureId !== null) {
            DB::table('ai_brain_prompts')->where('ai_brain_feature_id', $featureId)->where('key', 'keyword_classification')->where('version', 8)->delete();
        }
    }
};
