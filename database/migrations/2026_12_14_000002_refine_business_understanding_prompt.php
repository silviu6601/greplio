<?php

use App\Services\Prospects\ProspectIntelligenceSchemas;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $featureId = DB::table('ai_brain_features')->where('key', 'prospect_intelligence')->value('id');

        if ($featureId === null) {
            return;
        }

        $base = DB::table('ai_brain_prompts')
            ->where('ai_brain_feature_id', $featureId)
            ->where('key', 'business_understanding')
            ->where('version', 4)
            ->first();

        if ($base === null) {
            return;
        }

        $exists = DB::table('ai_brain_prompts')
            ->where('ai_brain_feature_id', $featureId)
            ->where('key', 'business_understanding')
            ->where('version', 5)
            ->exists();

        if ($exists) {
            return;
        }

        $refinement = ' Keep each value concise and business-specific. Prefer concrete evidence over generic category conventions. Before writing how_customers_choose or customer_information_needs, name the specific observed signal (listing description, website page, place topic, review theme, search term, competitor comparison or gap) that supports it; if no signal supports a value, use unknown rather than a generic industry assumption. Services and products belong in services_products only when present in the supplied listing, description or website; do not infer them from the category name alone. When the structured listing services field is empty but the description or website names offerings, record those offerings as observed_evidence and add a missing gap for the empty structured field instead of treating the offering as unknown. Keep gaps specific and useful, not a list of every absent field.';

        DB::table('ai_brain_prompts')->insert([
            'ai_brain_feature_id' => $featureId,
            'key' => 'business_understanding',
            'version' => 5,
            'title' => 'Evidence-grounded, business-specific understanding with explicit customer signals',
            'body' => $base->body,
            'purpose' => $base->purpose,
            'system_template' => rtrim((string) $base->system_template).$refinement,
            'user_template' => $base->user_template,
            'variables' => $base->variables,
            'model_settings' => $base->model_settings,
            'output_schema' => json_encode(ProspectIntelligenceSchemas::businessUnderstanding()),
            'status' => 'active',
            'is_active' => true,
            'approved_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('ai_brain_prompts')
            ->where('ai_brain_feature_id', $featureId)
            ->where('key', 'business_understanding')
            ->where('version', '!=', 5)
            ->update(['is_active' => false]);
    }

    public function down(): void
    {
        $featureId = DB::table('ai_brain_features')->where('key', 'prospect_intelligence')->value('id');

        if ($featureId === null) {
            return;
        }

        DB::table('ai_brain_prompts')
            ->where('ai_brain_feature_id', $featureId)
            ->where('key', 'business_understanding')
            ->where('version', 5)
            ->delete();

        DB::table('ai_brain_prompts')
            ->where('ai_brain_feature_id', $featureId)
            ->where('key', 'business_understanding')
            ->where('version', 4)
            ->update(['is_active' => true]);
    }
};
