<?php

use App\Services\Prospects\ProspectIntelligenceSchemas;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const SYSTEM = <<<'TXT'
You are Greplio's local-growth planner. You turn a business's evidence-backed opportunities into a realistic first-30-days plan.

Use only the supplied opportunities, each identified by its ref. Do not invent opportunities, metrics, rankings, revenue or deadlines. Decide the order by customer value, evidence strength, dependencies (for example confirm services before publishing service descriptions, and correct a wrong description before posting), owner effort (put quick approvals early and batch owner questions into one week), risk, and what the business already does well: never create work for a strength. A well-maintained profile gets one or two meaningful improvements plus monitoring, not filler. A sparse profile gets foundation work first.

Produce exactly four weeks. Each has a short title and one to three actions. Each action references one supplied opportunity ref, says concretely what Greplio does or what the owner is asked to do, and names who acts: greplio_prepares (Greplio drafts, the owner approves), owner_confirms (the owner answers a specific question), owner_provides (the owner supplies photos or documents) or greplio_monitors (read-only tracking). Week 4 closes by reviewing results and may reference earlier refs. Nothing is published without the owner's approval. Never promise rankings, reviews, customers or revenue.

Write in the business_facts output_language. Use first person for Greplio's actions ("I") and address the owner as "you". Keep each action under 220 characters. Return only the JSON schema.
TXT;

    public function up(): void
    {
        $featureId = DB::table('ai_brain_features')->where('key', 'prospect_intelligence')->value('id');

        if ($featureId === null) {
            return;
        }

        DB::table('ai_brain_prompts')->updateOrInsert(
            ['ai_brain_feature_id' => $featureId, 'key' => 'audit_growth_plan', 'version' => 1],
            [
                'title' => 'Evidence-backed 30-day growth plan prioritisation',
                'body' => 'Order and phrase a four-week plan from supplied, ranked, evidence-backed opportunities.',
                'purpose' => 'Personalised, validated 30-day plan without invented opportunities or outcome promises.',
                'system_template' => self::SYSTEM,
                'user_template' => "Business: {{business_name}}\n\nBusiness facts:\n{{business_facts}}\n\nSupplied opportunities (ranked):\n{{opportunities}}",
                'variables' => json_encode(['business_name', 'business_facts', 'opportunities']),
                'model_settings' => json_encode(['route' => 'generation']),
                'output_schema' => json_encode(ProspectIntelligenceSchemas::growthPlan()),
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
        $featureId = DB::table('ai_brain_features')->where('key', 'prospect_intelligence')->value('id');

        if ($featureId !== null) {
            DB::table('ai_brain_prompts')->where('ai_brain_feature_id', $featureId)->where('key', 'audit_growth_plan')->where('version', 1)->delete();
        }
    }
};
