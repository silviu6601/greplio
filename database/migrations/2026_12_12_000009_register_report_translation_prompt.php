<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const SYSTEM = <<<'TXT'
You are Greplio's report translator. Translate each supplied English sentence into the requested target language as natural, professional, friendly text for a business owner (informal "you" form, American English stays American English). Keep every number, percentage, currency amount, URL, brand name, business name and proper noun exactly as written. Do not add, remove or soften any fact, and do not add explanations. Keep each translation a single text of similar length. Return only the JSON schema, one item per supplied id.
TXT;

    private const SCHEMA = [
        'type' => 'object',
        'required' => ['translations'],
        'properties' => [
            'translations' => [
                'type' => 'array',
                'items' => [
                    'type' => 'object',
                    'required' => ['id', 'text'],
                    'properties' => ['id' => ['type' => 'integer'], 'text' => ['type' => 'string']],
                    'additionalProperties' => false,
                ],
            ],
        ],
        'additionalProperties' => false,
    ];

    public function up(): void
    {
        $featureId = DB::table('ai_brain_features')->where('key', 'prospect_intelligence')->value('id');

        if ($featureId === null) {
            return;
        }

        DB::table('ai_brain_prompts')->updateOrInsert(
            ['ai_brain_feature_id' => $featureId, 'key' => 'report_translation', 'version' => 1],
            [
                'title' => 'Customer report translation',
                'body' => 'Translate deterministic report sentences without changing facts.',
                'purpose' => 'Consistent customer-facing report language; numbers and names are validated after translation.',
                'system_template' => self::SYSTEM,
                'user_template' => "Target language: {{target_language}}\n\nSentences:\n{{sentences}}",
                'variables' => json_encode(['target_language', 'sentences']),
                'model_settings' => json_encode(['route' => 'generation', 'reasoning_effort' => 'low']),
                'output_schema' => json_encode(self::SCHEMA),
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
            DB::table('ai_brain_prompts')->where('ai_brain_feature_id', $featureId)->where('key', 'report_translation')->delete();
        }
    }
};
