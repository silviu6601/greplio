<?php

namespace App\Services\Greplio;

use App\Models\BrandVoiceSetting;
use App\Models\BusinessProfileSnapshot;
use App\Models\Location;
use App\Models\LocationContentIdea;
use App\Models\LocationGrowthPlan;
use App\Models\LocationSeoSuggestion;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Grounded Google Business Profile post copy generator.
 *
 * Only approved/customer-supplied context (idea, growth-plan guardrails,
 * profile snapshot facts, brand voice, verified event facts) is used.
 * Never invents offers, prices, events, hours, or claims.
 */
class GooglePostTextGenerator
{
    /**
     * @return array{post_text: string, cta_type: ?string, cta_url: ?string, language_code: ?string}
     */
    public function generate(LocationSeoSuggestion $post): array
    {
        $context = $this->buildContext($post);

        $payload = [
            'model' => $this->model(),
            'input' => [
                ['role' => 'system', 'content' => $this->systemPrompt()],
                ['role' => 'user', 'content' => json_encode($context, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)],
            ],
            'text' => [
                'format' => $this->responseSchema(),
            ],
            'max_output_tokens' => $this->maxOutputTokens(),
            'reasoning' => ['effort' => 'low'],
        ];

        $response = $this->postWithRetry($payload);

        if ($response->failed()) {
            throw new RuntimeException('openai_'.$response->status());
        }

        $text = $this->extractText($response->json());
        $decoded = is_array(json_decode((string) $text, true)) ? json_decode((string) $text, true) : [];

        $postText = trim((string) ($decoded['post_text'] ?? ''));
        if (blank($postText)) {
            throw new RuntimeException('openai_empty_response');
        }

        return [
            'post_text' => Str::limit($postText, 1500),
            'cta_type' => filled($decoded['cta_type'] ?? null) ? (string) $decoded['cta_type'] : null,
            'cta_url' => filled($decoded['cta_url'] ?? null) ? (string) $decoded['cta_url'] : null,
            'language_code' => filled($decoded['language_code'] ?? null) ? (string) $decoded['language_code'] : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildContext(LocationSeoSuggestion $post): array
    {
        /** @var Location|null $location */
        $location = $post->location;

        $growthPlan = $location
            ? LocationGrowthPlan::query()->where('location_id', $location->id)->first()
            : null;

        $snapshot = $location
            ? BusinessProfileSnapshot::query()
                ->where('tenant_id', $location->tenant_id)
                ->where('location_id', $location->id)
                ->latest('synced_at')
                ->first()
            : null;

        $brandVoice = $post->tenant_id
            ? BrandVoiceSetting::query()->where('tenant_id', $post->tenant_id)->first()
            : null;

        $idea = $post->post_source === 'idea_source' && $post->post_source_record_id
            ? LocationContentIdea::query()->find($post->post_source_record_id)
            : null;

        $sourceSuggestion = $post->post_source_record_id && ! $idea
            ? LocationSeoSuggestion::query()->find($post->post_source_record_id)
            : null;

        return [
            'post' => [
                'title' => $post->title,
                'summary' => $post->summary,
                'existing_draft' => $post->suggested_post_text,
                'post_type' => $post->post_type ?? 'update',
                'language' => $this->languageFor($location),
            ],
            'location' => $location ? [
                'name' => $location->name,
                'city' => $location->city,
                'state' => $location->state,
                'country' => $location->country,
                'address' => $location->formatted_address,
                'website' => $location->website_url,
            ] : [],
            'business_type' => $snapshot?->primary_category
                ?: ($snapshot?->additional_categories[0] ?? null),
            'business_profile' => $snapshot ? [
                'business_name' => $snapshot->business_name,
                'primary_category' => $snapshot->primary_category,
                'additional_categories' => $snapshot->additional_categories,
                'description' => $snapshot->description,
                'work_hours' => $snapshot->work_hours,
                'rating' => $snapshot->rating,
                'review_count' => $snapshot->review_count,
            ] : [],
            'customer_idea' => $idea ? [
                'content' => $idea->content,
                'source_url' => $idea->source_url,
            ] : null,
            'greplio_suggestion' => $sourceSuggestion ? [
                'title' => $sourceSuggestion->title,
                'summary' => $sourceSuggestion->summary,
                'recommendation' => $sourceSuggestion->suggested_post_text,
                'reason' => $sourceSuggestion->reason,
                'evidence' => $sourceSuggestion->evidence,
                'needs_verification' => $sourceSuggestion->status === 'needs_verification',
                'verify_before_publishing' => $sourceSuggestion->metadata['verify_before_publishing'] ?? null,
            ] : null,
            'approved_business_facts' => $growthPlan ? [
                'services' => $growthPlan->planned_services ?? [],
                'products' => $growthPlan->planned_products ?? [],
                'offers' => $growthPlan->planned_offers ?? [],
                'events' => $growthPlan->planned_events ?? [],
                'notes' => $growthPlan->notes,
            ] : [],
            'review_evidence' => $post->post_source === 'review_driven' || $post->suggestion_type === 'review_driven_content'
                ? [
                    'reason' => $post->reason,
                    'evidence' => $post->evidence,
                ]
                : null,
            'verified_source' => [
                'title' => $post->source_event_title,
                'date' => $post->source_event_date?->toDateString(),
                'domain' => $post->source_domain,
            ],
            'brand_voice' => $brandVoice ? $brandVoice->summary() : null,
        ];
    }

    private function systemPrompt(): string
    {
        return <<<'PROMPT'
You write short, specific Google Business Profile posts for a multi-location
business. Return ONLY JSON matching the schema.

Rules:
- Ground every statement in the supplied context: customer idea, approved
  business facts, Greplio suggestion context, review evidence, verified event
  facts, official profile data, business type, and brand voice.
- Do NOT invent services, offers, prices, events, hours, medical claims,
  testimonials, guarantees, or urgency.
- Do NOT quote or paraphrase individual reviews as testimonials; review
  evidence may only be used as general, anonymized context.
- If a fact is uncertain, omit it or ask the reader to check.
- Do NOT use generic filler like "Looking for something to do nearby?" when
  real context exists. Write something specific to this business.
- Keep the post under ~1500 characters, natural, and customer-safe.
- Match the location language when supplied.
- Suggest a CTA only from: BOOK, ORDER, SHOP, LEARN_MORE, SIGN_UP, CALL.
  Only include a CTA URL when a real, relevant destination is known.
- Google posts are never auto-published; a human always reviews.
PROMPT;
    }

    /**
     * @return array<string, mixed>
     */
    private function responseSchema(): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['post_text'],
            'properties' => [
                'post_text' => ['type' => 'string'],
                'cta_type' => ['type' => ['string', 'null']],
                'cta_url' => ['type' => ['string', 'null']],
                'language_code' => ['type' => ['string', 'null']],
            ],
        ];
    }

    private function languageFor(?Location $location): string
    {
        $country = strtoupper((string) ($location?->country));

        return match ($country) {
            'RO' => 'ro',
            'DE' => 'de',
            'FR' => 'fr',
            'IT' => 'it',
            'ES' => 'es',
            default => 'en',
        };
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function postWithRetry(array $payload): Response
    {
        $attempts = (int) config('services.greplio.google_post_ai_max_attempts', 2);
        $lastResponse = null;

        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            try {
                $response = Http::baseUrl($this->baseUrl())
                    ->withToken($this->apiKey())
                    ->acceptJson()
                    ->asJson()
                    ->timeout((int) config('services.greplio.google_post_ai_timeout', 60))
                    ->connectTimeout((int) config('services.greplio.google_post_ai_connect_timeout', 5))
                    ->post('/responses', $payload);
            } catch (ConnectionException) {
                if ($attempt >= $attempts) {
                    throw new RuntimeException('openai_network_error');
                }

                continue;
            }

            if (! $response->serverError() || $attempt >= $attempts) {
                return $response;
            }

            $lastResponse = $response;
        }

        return $lastResponse ?? throw new RuntimeException('openai_unknown_error');
    }

    /**
     * @param  array<string, mixed>|null  $json
     */
    private function extractText(?array $json): string
    {
        if (! is_array($json)) {
            return '';
        }

        foreach (['output', 'choices'] as $key) {
            $items = $json[$key] ?? [];
            if (! is_array($items)) {
                continue;
            }
            foreach ($items as $item) {
                $content = is_array($item) ? ($item['content'] ?? null) : null;
                if (! is_array($content)) {
                    continue;
                }
                foreach ($content as $part) {
                    if (is_array($part) && ($part['type'] ?? null) === 'output_text') {
                        return (string) ($part['text'] ?? '');
                    }
                }
            }
        }

        return (string) ($json['text'] ?? '');
    }

    private function baseUrl(): string
    {
        return (string) config('services.greplio.openai_base_url', 'https://api.openai.com/v1');
    }

    private function apiKey(): string
    {
        $key = (string) config('services.greplio.openai_api_key');
        if (blank($key)) {
            throw new RuntimeException('openai_api_key_not_configured');
        }

        return $key;
    }

    private function model(): string
    {
        return (string) config('services.greplio.google_post_text_model', 'gpt-4.1-mini');
    }

    private function maxOutputTokens(): int
    {
        return (int) config('services.greplio.google_post_ai_max_output_tokens', 1200);
    }
}
