<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const RULE = <<<'TXT'


Report language versus content language: the audit report is English, but public business content is written for customers. Write description.text, service names and descriptions, and Google post titles and bodies in market.output_language. Write everything the owner reads inside the audit in English: description.evidence, every confirmation_requests topic and question, and the review_growth_plan steps. Ask for opening hours and contact details through confirmation_requests only when they are missing from the facts.

Never assume a facility or offering (for example a terrace, parking, delivery or specific products) that is not in the supplied facts; ask instead. Never suggest asking only satisfied or happy customers, filtering customers, incentives, scripted or five-star wording for reviews. For a sparse profile do not write a description from the name and address alone; ask specific questions, and still keep a grounded photo shot list and neutral review invitation.
TXT;

    public function up(): void
    {
        $featureId = DB::table('ai_brain_features')->where('key', 'profile_optimisation')->value('id');

        if ($featureId === null) {
            return;
        }

        $source = DB::table('ai_brain_prompts')->where('ai_brain_feature_id', $featureId)->where('key', 'prepared_work_generation')->where('version', 4)->first();

        if ($source === null) {
            return;
        }

        $row = (array) $source;
        unset($row['id']);
        $row['version'] = 5;
        $row['system_template'] = rtrim((string) $source->system_template).self::RULE;
        $row['status'] = 'active';
        $row['is_active'] = true;
        $row['approved_at'] = now();
        $row['created_at'] = now();
        $row['updated_at'] = now();

        DB::table('ai_brain_prompts')->updateOrInsert(
            ['ai_brain_feature_id' => $featureId, 'key' => 'prepared_work_generation', 'version' => 5],
            $row,
        );
    }

    public function down(): void
    {
        $featureId = DB::table('ai_brain_features')->where('key', 'profile_optimisation')->value('id');

        if ($featureId !== null) {
            DB::table('ai_brain_prompts')->where('ai_brain_feature_id', $featureId)->where('key', 'prepared_work_generation')->where('version', 5)->delete();
        }
    }
};
