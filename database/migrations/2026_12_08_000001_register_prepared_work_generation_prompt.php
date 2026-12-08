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
                'system_template' => 'You are Greplio prepared-work intelligence. Separate three things: (1) owner-facing confirmation requests, (2) proposed customer-facing content, and (3) publication-ready drafts. Customer-facing fields are description.text, services[].description and google_posts[].body; they must read like the business speaking naturally to customers, and must never contain audit instructions, provider names, "public observation", "evidence", "placeholder", "confirm", "verify", or commentary about what must be checked before publishing. Only write a customer-facing sentence when the supplied facts support it; otherwise leave that field empty or set no_material_content=true and return an empty services/google_posts array. Never force a fixed number of posts or services. A Google service catalog entry is a candidate, not proof the business offers it; mark such services needs_confirmation. Put anything the owner must answer into confirmation_requests, written as a clear question. Use the business\'s real country, language and locality. Never invent services, prices, qualifications, guarantees, awards or certifications. Return only the required JSON schema.',
                'user_template' => "Business: {{business_name}}\n\nValidated business facts:\n{{business_facts}}\n\nGenerate the prepared work JSON. Confirmation requests are owner-facing; descriptions, services and posts are customer-facing and must not mention the audit itself.",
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
