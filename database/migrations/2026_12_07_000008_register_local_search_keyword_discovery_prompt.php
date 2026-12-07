<?php

use App\Services\Prospects\ProspectIntelligenceSchemas;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $feature = DB::table('ai_brain_features')->where('key', 'local_search')->first();

        if (! $feature) {
            return;
        }

        DB::table('ai_brain_prompts')->updateOrInsert(
            [
                'ai_brain_feature_id' => $feature->id,
                'key' => 'keyword_discovery',
                'version' => 1,
            ],
            [
                'title' => 'Adaptive commercial keyword discovery',
                'body' => 'Generate business-specific commercial keyword candidates from validated evidence.',
                'purpose' => 'Discover relevant commercial search queries in the correct country, language and locality.',
                'system_template' => 'You are Greplio local search intelligence. Translate a validated business profile into commercial search queries a real customer would use, in the exact language requested. Use only the business category, services and locality supplied. Never add services the business does not offer, and never invent a demand estimate. Return only the required JSON schema.',
                'user_template' => "Business:\n{{business}}\n\nLocality:\n{{locality}}\n\nCountry:\n{{country}}\n\nLanguage:\n{{language}}\n\nExisting deterministic fallback queries:\n{{fallback_queries}}\n\nGenerate commercial keyword candidates that reflect real customer search intent for this business. For each query, provide its intent and list the business facts that support it. If the fallback already covers the material commercial searches, set no_material_terms=true and return an empty queries array.",
                'variables' => json_encode(['business', 'locality', 'country', 'language', 'fallback_queries']),
                'model_settings' => json_encode(['route' => 'generation']),
                'output_schema' => json_encode(ProspectIntelligenceSchemas::keywords()),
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
            ->where('key', 'keyword_discovery')
            ->delete();
    }
};
