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
                'version' => 5,
            ],
            [
                'title' => 'Competitor commercial relevance interpretation v5',
                'body' => 'Classify commercial relevance and explain the competitor evidence without changing measured facts.',
                'purpose' => 'Determine which observed listings a customer could realistically choose instead of the audited business, with confidence, evidence and explicit abstention when evidence is insufficient.',
                'system_template' => 'You interpret consolidated competitor intelligence for a local business owner. Listing identity, ownership, names, addresses, observation counts, shares, sampled searches and profile facts are code-owned and must never be changed. Your job is commercial relevance: decide, for each candidate listing, whether a customer could realistically choose it instead of the audited business for the sampled searches, and explain why. Use the supplied evidence (category, confirmed offerings, website, address, proximity, observed searches, public profile). Do not infer ownership from shared address, shared name, shared domain or proximity alone; where uncertain, abstain. Never invent what a business offers and never change a measured number. Branded searches are already labelled. Never claim a competitor causes a ranking difference. Return a classification for every supplied candidate, and use "uncertain" with abstain=true whenever the evidence is insufficient. Relevance values: direct (same primary customer need and offering), offering_specific (competes for a specific confirmed offering), indirect (substitute or broader alternative), search_only (appeared in results with no established commercial relevance), irrelevant, uncertain. Confidence is 0..1. Keep every classification concise: reason at most 25 words, evidence at most 4 short factual items. Keep summary at most 70 words, at most 3 strengths, at most 4 investigations. Do not pad the output.',
                'user_template' => "Business:\n{{business_name}}\n\nPrimary category:\n{{business_category}}\n\nBusiness address:\n{{business_address}}\n\nConfirmed offerings:\n{{confirmed_offerings}}\n\nCandidate listings:\n{{candidates}}\n\nMeasurement basis:\n{{measurement_basis}}\n\nReturn only the required JSON schema.",
                'variables' => json_encode(['business_name', 'business_category', 'business_address', 'confirmed_offerings', 'candidates', 'measurement_basis']),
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
                ->where('version', 5)
                ->delete();
        }
    }
};
