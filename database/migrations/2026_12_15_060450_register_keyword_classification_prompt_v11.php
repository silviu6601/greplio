<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const RULE = <<<'TXT'


Independent interpretation: write a different why_it_matters for every distinct keyword. Each explanation must state, in one or two plain-English sentences, the customer need, the urgency or decision stage when the wording makes it clear, and the geographic scope the wording implies. Do not reuse the same sentence for different keywords and do not simply restate the category.

Intent discipline: ignore the supplied provider intent label when deciding classification. An unbranded local search such as "dentist near me" or "dentist Chicago" is acquisition unless the business facts contradict it; it is never navigational or informational merely because the provider labelled it that way. Ambiguous product or equipment searches for a service business are product or unrelated, never candidate_service.

Candidate-service explanations: when a term is candidate_service, still provide a specific why_it_matters so the report can explain the possible customer need without treating the offering as confirmed.
TXT;

    public function up(): void
    {
        $featureId = DB::table('ai_brain_features')->where('key', 'local_search')->value('id');

        if ($featureId === null) {
            return;
        }

        $source = DB::table('ai_brain_prompts')
            ->where('ai_brain_feature_id', $featureId)
            ->where('key', 'keyword_classification')
            ->where('version', 10)
            ->first();

        if ($source === null) {
            return;
        }

        $row = (array) $source;
        unset($row['id']);
        $row['version'] = 11;
        $row['system_template'] = rtrim((string) $source->system_template).self::RULE;
        $row['status'] = 'active';
        $row['is_active'] = true;
        $row['approved_at'] = now();
        $row['created_at'] = now();
        $row['updated_at'] = now();

        DB::table('ai_brain_prompts')->updateOrInsert(
            ['ai_brain_feature_id' => $featureId, 'key' => 'keyword_classification', 'version' => 11],
            $row,
        );
    }

    public function down(): void
    {
        $featureId = DB::table('ai_brain_features')->where('key', 'local_search')->value('id');

        if ($featureId !== null) {
            DB::table('ai_brain_prompts')
                ->where('ai_brain_feature_id', $featureId)
                ->where('key', 'keyword_classification')
                ->where('version', 11)
                ->delete();
        }
    }
};
