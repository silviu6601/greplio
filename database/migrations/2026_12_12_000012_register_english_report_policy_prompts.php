<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const POLICY = <<<'TXT'


Report rules (apply to every sentence you write):
- The report is always English. Keep customer search terms, business names and quoted reviews in their original language, with a short English explanation where useful.
- Review requests: recommend a neutral invitation sent to every eligible customer regardless of how their visit went. Never suggest asking only satisfied, happy or loyal customers, filtering or screening customers, incentives or discounts for reviews, scripted or five-star wording, or pressure for positive reviews.
- Never assume a facility, service, product, menu item, terrace, parking or opening hours that is not in the supplied verified facts. When an offering is plausible but unverified, make it an owner question.
- Say what is already prepared only when the supplied evidence shows a prepared artifact; otherwise say you will prepare it once the owner confirms the needed fact.
- Do not promise rankings, reviews, customers or revenue.
TXT;

    public function up(): void
    {
        $featureId = DB::table('ai_brain_features')->where('key', 'prospect_intelligence')->value('id');

        if ($featureId === null) {
            return;
        }

        foreach (['audit_growth_plan' => 2, 'opportunity_prioritization' => 4] as $key => $version) {
            $source = DB::table('ai_brain_prompts')
                ->where('ai_brain_feature_id', $featureId)
                ->where('key', $key)
                ->where('version', '<', $version)
                ->orderByDesc('version')
                ->first();

            if ($source === null) {
                continue;
            }

            $row = (array) $source;
            unset($row['id']);
            $row['version'] = $version;
            $row['system_template'] = rtrim((string) $source->system_template).self::POLICY;
            $row['title'] = preg_replace('/ \(english report policy\)$/', '', (string) $source->title).' (english report policy)';
            $row['status'] = 'active';
            $row['is_active'] = true;
            $row['approved_at'] = now();
            $row['created_at'] = now();
            $row['updated_at'] = now();

            DB::table('ai_brain_prompts')->updateOrInsert(
                ['ai_brain_feature_id' => $featureId, 'key' => $key, 'version' => $version],
                $row,
            );
        }
    }

    public function down(): void
    {
        $featureId = DB::table('ai_brain_features')->where('key', 'prospect_intelligence')->value('id');

        if ($featureId !== null) {
            DB::table('ai_brain_prompts')->where('ai_brain_feature_id', $featureId)->where('key', 'audit_growth_plan')->where('version', 2)->delete();
            DB::table('ai_brain_prompts')->where('ai_brain_feature_id', $featureId)->where('key', 'opportunity_prioritization')->where('version', 4)->delete();
        }
    }
};
