<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const RULE = <<<'TXT'


Search-need grouping: city, state, region and postal wordings that name the same customer need are one search, not several. Keep one clean representative wording and classify the rest as duplicate wording; never present duplicate variants as separate demand.

Candidate-service discipline: a candidate service must name a distinct offering or venue type the business could plausibly provide. A generic modifier of the category is not automatically an offering. Mark different business models (for example a mobile or rental variant of a fixed-venue business) as unrelated unless the business facts support them. Do not manufacture owner questions from low-value keyword suggestions.

Demand scope: never call a country-level keyword estimate local demand, and never treat missing demand as zero. If the customer language is not English, write why_it_matters in English and keep the keyword untouched.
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
            ->where('version', 9)
            ->first();

        if ($source === null) {
            return;
        }

        $row = (array) $source;
        unset($row['id']);
        $row['version'] = 10;
        $row['system_template'] = rtrim((string) $source->system_template).self::RULE;
        $row['status'] = 'active';
        $row['is_active'] = true;
        $row['approved_at'] = now();
        $row['created_at'] = now();
        $row['updated_at'] = now();

        DB::table('ai_brain_prompts')->updateOrInsert(
            ['ai_brain_feature_id' => $featureId, 'key' => 'keyword_classification', 'version' => 10],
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
                ->where('version', 10)
                ->delete();
        }
    }
};
