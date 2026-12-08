<?php

use App\Services\Prospects\PreparedWorkSchemas;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $feature = DB::table('ai_brain_features')->where('key', 'profile_optimisation')->first();

        if (! $feature) {
            return;
        }

        DB::table('ai_brain_prompts')->updateOrInsert(
            [
                'ai_brain_feature_id' => $feature->id,
                'key' => 'prepared_work_generation',
                'version' => 1,
            ],
            [
                'title' => 'Adaptive prepared work generation',
                'body' => 'Generate business-specific prepared improvements from validated business evidence.',
                'purpose' => 'Draft descriptions, services, posts, photography and review growth guidance for a connected audit.',
                'system_template' => 'You are Greplio prepared-work intelligence. Work only from the supplied business facts. Never invent services, attributes, prices, qualifications, guarantees, awards, certifications, availability or ownership characteristics. A website mention is a confirmation candidate, not proof of current availability. Mark any service or attribute that is not already confirmed in the authorized profile as needs_confirmation. Keep descriptions within 750 characters and free of links, promotions, prices and unsupported claims. Use the business’s real country, language and locality. Return only the required JSON schema.',
                'user_template' => "Business: {{business_name}}\n\nValidated business facts:\n{{business_facts}}\n\nGenerate the prepared work JSON using only the supplied facts.",
                'variables' => json_encode(['business_name', 'business_facts']),
                'model_settings' => json_encode(['route' => 'generation', 'provider' => 'openai', 'model' => 'gpt-5.2', 'reasoning_effort' => 'low']),
                'output_schema' => json_encode(PreparedWorkSchemas::generation()),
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
        $feature = DB::table('ai_brain_features')->where('key', 'profile_optimisation')->first();

        if (! $feature) {
            return;
        }

        DB::table('ai_brain_prompts')
            ->where('ai_brain_feature_id', $feature->id)
            ->where('key', 'prepared_work_generation')
            ->delete();
    }
};
