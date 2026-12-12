<?php

use App\Services\Prospects\ProspectIntelligenceSchemas;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const LANGUAGE_RULE = ' Write every customer-visible sentence (summary, strengths, limitations, titles, observed, why_it_matters, improvement, greplio_can_help and prepared content) in {{report_language}}; keep field names, evidence keys and action keys exactly as specified. Do not return a separate description field; the description is prepared elsewhere.';

    public function up(): void
    {
        $featureId = DB::table('ai_brain_features')->where('key', 'prospect_intelligence')->value('id');

        if ($featureId === null) {
            return;
        }

        $understanding = DB::table('ai_brain_prompts')->where('ai_brain_feature_id', $featureId)->where('key', 'business_understanding')->where('version', 2)->first();
        $prioritization = DB::table('ai_brain_prompts')->where('ai_brain_feature_id', $featureId)->where('key', 'opportunity_prioritization')->where('version', 2)->first();
        $settings = json_encode(['route' => 'generation', 'reasoning_effort' => 'low']);

        if ($understanding !== null) {
            DB::table('ai_brain_prompts')->updateOrInsert(
                ['ai_brain_feature_id' => $featureId, 'key' => 'business_understanding', 'version' => 3],
                $this->copy($understanding, $settings, $understanding->system_template, $understanding->user_template, $understanding->variables),
            );
        }

        if ($prioritization !== null) {
            $user = $prioritization->user_template."\n\nReport language:\n{{report_language}}";
            $variables = json_encode([...(array) json_decode((string) $prioritization->variables, true), 'report_language']);
            DB::table('ai_brain_prompts')->updateOrInsert(
                ['ai_brain_feature_id' => $featureId, 'key' => 'opportunity_prioritization', 'version' => 3],
                $this->copy($prioritization, $settings, $prioritization->system_template.self::LANGUAGE_RULE, $user, $variables, ProspectIntelligenceSchemas::prioritization()),
            );
        }
    }

    public function down(): void
    {
        $featureId = DB::table('ai_brain_features')->where('key', 'prospect_intelligence')->value('id');

        if ($featureId !== null) {
            DB::table('ai_brain_prompts')->where('ai_brain_feature_id', $featureId)->whereIn('key', ['business_understanding', 'opportunity_prioritization'])->where('version', 3)->delete();
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function copy(object $source, string $settings, string $system, string $user, mixed $variables, ?array $schema = null): array
    {
        return [
            'title' => $source->title.' (configurable model route)',
            'body' => $source->body,
            'purpose' => $source->purpose,
            'system_template' => $system,
            'user_template' => $user,
            'variables' => $variables,
            'model_settings' => $settings,
            'output_schema' => $schema !== null ? json_encode($schema) : $source->output_schema,
            'status' => 'active',
            'is_active' => true,
            'approved_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ];
    }
};
