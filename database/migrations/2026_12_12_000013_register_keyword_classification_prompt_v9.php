<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const RULE = <<<'TXT'


Reporting language: the customer report is English. Write why_it_matters in English. When a keyword is not English, begin why_it_matters with the plain-English meaning of the search, for example "Customers searching for bars in Iași want a list of places to go out." Never translate or alter the keyword itself. Do not describe a phrase as a popular or measured search; you have no demand data. Do not exclude products for a business that genuinely sells products. For a sparse profile, one well-supported acquisition term is enough; mark other plausible offerings requires_confirmation instead of inventing diversity.
TXT;

    public function up(): void
    {
        $featureId = DB::table('ai_brain_features')->where('key', 'local_search')->value('id');

        if ($featureId === null) {
            return;
        }

        $source = DB::table('ai_brain_prompts')->where('ai_brain_feature_id', $featureId)->where('key', 'keyword_classification')->where('version', 8)->first();

        if ($source === null) {
            return;
        }

        $row = (array) $source;
        unset($row['id']);
        $row['version'] = 9;
        $row['system_template'] = rtrim((string) $source->system_template).self::RULE;
        $row['status'] = 'active';
        $row['is_active'] = true;
        $row['approved_at'] = now();
        $row['created_at'] = now();
        $row['updated_at'] = now();

        DB::table('ai_brain_prompts')->updateOrInsert(
            ['ai_brain_feature_id' => $featureId, 'key' => 'keyword_classification', 'version' => 9],
            $row,
        );
    }

    public function down(): void
    {
        $featureId = DB::table('ai_brain_features')->where('key', 'local_search')->value('id');

        if ($featureId !== null) {
            DB::table('ai_brain_prompts')->where('ai_brain_feature_id', $featureId)->where('key', 'keyword_classification')->where('version', 9)->delete();
        }
    }
};
