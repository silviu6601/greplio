<?php

namespace App\Services\Greplio\LocationSeoSuggestions;

use Illuminate\Support\Facades\Http;

class OpenAiLocationSeoGenerator implements LocationSeoAiGeneratorInterface
{
    /**
     * @param  array<string, mixed>  $input
     * @return array<int, array<string, mixed>>
     */
    public function generate(array $input): array
    {
        $apiKey = (string) config('services.greplio.openai_api_key');
        $model = (string) (config('services.greplio.location_seo_model') ?: config('services.greplio.openai_reply_model') ?: 'gpt-4.1-mini');

        if (blank($apiKey)) {
            throw new \RuntimeException('OpenAI API key is not configured.');
        }

        $response = Http::baseUrl((string) config('services.greplio.openai_base_url', 'https://api.openai.com/v1'))
            ->withToken($apiKey)
            ->acceptJson()
            ->asJson()
            ->timeout(45)
            ->post('/responses', [
                'model' => $model,
                'input' => [[
                    'role' => 'system',
                    'content' => <<<'PROMPT'
You are a local SEO strategist and copywriter for Google Business Profile growth.
Return JSON only with a top-level "suggestions" array.
For every suggestion with type google_post, seasonal_content, local_event_content, review_driven_content, offer, event, or product_service, include a complete ready-to-copy post package:
suggested_post_title, suggested_post_text, suggested_post_short_text, suggested_article_text when useful, suggested_photo_brief, suggested_alt_text, suggested_cta, suggested_local_keywords, suggested_hashtags, suggested_posting_date, suggested_posting_time, seo_score, seo_notes, compliance_warnings, reason, evidence.
Use natural human wording, location-specific context, the business category, and 1-3 grounded local/business keywords. Do not keyword stuff.
Mention events only when the input includes a local_event_search event with title/date/domain. Mention seasons only when the input includes a seasonal_calendar opportunity.
Do not invent discounts, offers, events, services, products, guarantees, sponsorships, partnerships, or medical/legal/financial claims. If an offer/event/product/service is only conditional, say "If this is planned and approved..."
Never include "AI generated", internal prompts, raw provider data, profile image URLs, reviewer profile URLs/images, cookies, sessions, CSRF, tokens, API keys, or secrets.
Suggestions only; Greplio does not post to Google automatically.
PROMPT,
                ], [
                    'role' => 'user',
                    'content' => json_encode($input, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                ]],
                'text' => [
                    'format' => [
                        'type' => 'json_object',
                    ],
                ],
            ]);

        if ($response->failed()) {
            throw new \RuntimeException('OpenAI location SEO generation failed.');
        }

        $text = (string) data_get($response->json(), 'output.0.content.0.text', data_get($response->json(), 'output_text', '{}'));
        $decoded = json_decode($text, true);

        return is_array($decoded) ? (array) ($decoded['suggestions'] ?? []) : [];
    }
}
