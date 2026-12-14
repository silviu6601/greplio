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
            ->where('version', 6)
            ->exists();

        if ($exists) {
            return;
        }

        $correction = ' Treat place topics, review topics and additional Google categories as popularity or candidate signals, not confirmed offerings. You may include them in services_products with status hypothesis and a note naming the source; do not mark them observed_evidence. how_customers_choose and customer_information_needs are always hypotheses: use hypothesis when at least one supplied signal supports them, otherwise unknown. target_customers may be inferred from location, category, offerings, place topics and customer search terms; mark it hypothesis when the inference is reasonable.';

        DB::table('ai_brain_prompts')->insert([
            'ai_brain_feature_id' => $featureId,
            'key' => 'business_understanding',
            'version' => 6,
            'title' => 'Evidence-grounded business understanding with candidate-signal discipline',
            'body' => $base->body,
            'purpose' => $base->purpose,
            'system_template' => rtrim((string) $base->system_template).$correction,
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
            ->where('version', '!=', 6)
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
            ->where('version', 6)
            ->delete();

        DB::table('ai_brain_prompts')
            ->where('ai_brain_feature_id', $featureId)
            ->where('key', 'business_understanding')
            ->where('version', 5)
            ->update(['is_active' => true]);
    }
};
