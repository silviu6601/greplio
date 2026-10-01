<?php

namespace App\Services\Greplio\Marketing;

use App\Constants\GreplioAiTask;
use App\Constants\MarketingContentType;
use App\Constants\MarketingPlatform;
use App\Constants\MarketingPostStatus;
use App\Models\MarketingContentPillar;
use App\Models\MarketingPost;
use Illuminate\Support\Facades\Log;

/**
 * Structured Greplio corporate social generation.
 *
 * One core idea is generated, then platform-native variants. Output is
 * validated server-side (schema, approved facts, claim safety, anti-repetition)
 * before it is ever stored.
 */
class MarketingSocialContentGenerator
{
    public function __construct(
        private readonly MarketingAiGateway $gateway,
        private readonly MarketingReferenceData $reference,
        private readonly MarketingAntiRepetitionService $antiRepetition,
        private readonly MarketingPlatformVariantBuilder $variantBuilder,
        private readonly MarketingClaimValidator $claimValidator,
        private readonly MarketingCostGuard $costGuard,
    ) {}

    /**
     * @param  array<string, mixed>  $options
     * @return array{ok: bool, error: ?string, violations: array<int, string>, attempts: int}
     */
    public function generate(MarketingPost $post, array $options = []): array
    {
        $pillarKey = (string) ($options['pillar_key'] ?? $post->pillar?->key ?? '');
        $packet = $this->reference->packet($pillarKey, $post);

        if (! $this->costGuard->allow(GreplioAiTask::MARKETING_SOCIAL)) {
            return $this->failure($post, 'daily_limit_reached', ['daily_limit_reached']);
        }

        $maxAttempts = 1 + max(0, (int) ($options['max_regenerations'] ?? 1));
        $violations = [];
        $repairUsed = false;

        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            $response = $this->gateway->generate(
                GreplioAiTask::MARKETING_SOCIAL,
                [
                    'messages' => [
                        ['role' => 'system', 'content' => self::systemPrompt()],
                        ['role' => 'user', 'content' => (string) json_encode($this->promptPayload($post, $packet), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)],
                    ],
                ],
                [
                    'structured' => true,
                    'schema_name' => 'greplio_marketing_social',
                    'schema' => $this->responseSchema($post->targetPlatformValues()),
                    'max_output_tokens' => (int) config('services.greplio.ai_manager.tasks.marketing_social.max_output_tokens', 6000),
                ],
                $post,
            );

            if (! $response['ok'] || $response['result'] === null) {
                /*
                 * The shared provider classifies a model answer that is not a
                 * decodable JSON object as empty_response (see
                 * AbstractOpenAiCompatibleTextProvider::structuredOrFail).
                 * For marketing that is the same server-side failure as a
                 * structurally wrong schema, so it is reported as such while
                 * the raw provider category stays recorded in the generation
                 * run for observability.
                 */
                $category = (string) ($response['category'] ?? 'unknown');
                $error = in_array($category, ['empty_response', 'invalid_payload'], true)
                    ? 'invalid_schema'
                    : 'provider_'.$category;

                return $this->failure($post, $error, [$error]);
            }

            $result = $response['result'];
            $structured = is_array($result->structured) ? $result->structured : $this->decode($result->content);

            if ($structured === null) {
                $violations = ['invalid_schema'];

                continue;
            }

            $schemaErrors = $this->validateStructure($structured);

            if ($schemaErrors !== []) {
                $violations = $schemaErrors;

                continue;
            }

            $claimResult = $this->claimValidator->validate($this->flatten($structured));

            if (! $claimResult['ok']) {
                Log::warning('greplio.marketing.claim_rejected', [
                    'marketing_post_uuid' => $post->uuid,
                    'rules' => $claimResult['hard_failures'],
                ]);

                /*
                 * Bounded compliance repair: one extra provider call that keeps
                 * the topic and structure and removes only the flagged claims.
                 * Validation is re-run on the repaired content; a second
                 * rejection fails the post exactly as before.
                 */
                if ($repairUsed) {
                    return $this->failure($post, 'claim_rejected', $claimResult['hard_failures']);
                }

                $repairUsed = true;
                $repaired = $this->repair($post, $structured, $claimResult['hard_failures'], $packet);

                if ($repaired === null) {
                    return $this->failure($post, 'claim_repair_failed', $claimResult['hard_failures']);
                }

                $structured = $repaired;
                $schemaErrors = $this->validateStructure($structured);

                if ($schemaErrors !== []) {
                    return $this->failure($post, 'invalid_schema', $schemaErrors);
                }

                $claimResult = $this->claimValidator->validate($this->flatten($structured));

                if (! $claimResult['ok']) {
                    Log::warning('greplio.marketing.claim_repair_rejected', [
                        'marketing_post_uuid' => $post->uuid,
                        'rules' => $claimResult['hard_failures'],
                    ]);

                    return $this->failure($post, 'claim_rejected', $claimResult['hard_failures']);
                }
            }

            $repetition = $this->antiRepetition->check(
                (string) $structured['internal_title'],
                array_merge($packet['recent']['titles'], $packet['recent']['topics'], $packet['recent']['hooks']),
            );

            if ($repetition['duplicate'] && $attempt < $maxAttempts) {
                $violations = ['duplicate_topic'];

                continue;
            }

            if ($repetition['duplicate']) {
                return $this->failure($post, 'duplicate_topic', ['duplicate_topic']);
            }

            $this->persist($post, $structured, $result->provider, $result->model, $packet);

            return ['ok' => true, 'error' => null, 'violations' => [], 'attempts' => $attempt];
        }

        return $this->failure($post, $violations[0] ?? 'generation_failed', $violations);
    }

    /**
     * One bounded compliance repair for structurally valid content whose claims
     * were rejected. The provider call is recorded like any other attempt.
     *
     * @param  array<string, mixed>  $structured
     * @param  array<int, string>  $violations
     * @param  array<string, mixed>  $packet
     * @return array<string, mixed>|null
     */
    private function repair(MarketingPost $post, array $structured, array $violations, array $packet): ?array
    {
        $response = $this->gateway->generate(
            GreplioAiTask::MARKETING_SOCIAL,
            [
                'messages' => [
                    ['role' => 'system', 'content' => self::repairSystemPrompt()],
                    ['role' => 'user', 'content' => (string) json_encode([
                        'violations' => array_values($violations),
                        'instruction' => 'Remove or rewrite only the unsupported claims listed in violations. Keep the topic, pillar, platforms, structure and CTA that are already compliant.',
                        'approved_product_facts' => $packet['facts'],
                        'content_to_repair' => $structured,
                    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)],
                ],
            ],
            [
                'structured' => true,
                'schema_name' => 'greplio_marketing_social',
                'schema' => $this->responseSchema($post->targetPlatformValues()),
                'max_output_tokens' => (int) config('services.greplio.ai_manager.tasks.marketing_social.max_output_tokens', 6000),
            ],
            $post,
        );

        if (! $response['ok'] || $response['result'] === null) {
            return null;
        }

        $result = $response['result'];

        return is_array($result->structured) ? $result->structured : $this->decode($result->content);
    }

    /**
     * AI "improve copy" / "regenerate variant" entry point.
     *
     * @return array{ok: bool, error: ?string, text: ?string}
     */
    public function rewrite(MarketingPost $post, string $instruction, ?string $platform = null): array
    {
        $response = $this->gateway->generate(
            GreplioAiTask::MARKETING_REWRITE,
            [
                'messages' => [
                    ['role' => 'system', 'content' => self::rewriteSystemPrompt()],
                    ['role' => 'user', 'content' => (string) json_encode([
                        'instruction' => $instruction,
                        'platform' => $platform,
                        'current_copy' => $post->core_copy,
                        'brand_facts' => $this->reference->facts(),
                        'forbidden_claims' => $this->reference->forbiddenClaims(),
                    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)],
                ],
            ],
            [
                'structured' => true,
                'schema_name' => 'greplio_marketing_rewrite',
                'schema' => self::rewriteSchema(),
                'max_output_tokens' => (int) config('services.greplio.ai_manager.tasks.marketing_rewrite.max_output_tokens', 3000),
            ],
            $post,
        );

        if (! $response['ok'] || $response['result'] === null) {
            return ['ok' => false, 'error' => 'provider_'.($response['category'] ?? 'unknown'), 'text' => null];
        }

        $structured = is_array($response['result']->structured)
            ? $response['result']->structured
            : $this->decode($response['result']->content);

        $text = is_array($structured) ? trim((string) ($structured['text'] ?? '')) : '';

        if ($text === '') {
            return ['ok' => false, 'error' => 'invalid_schema', 'text' => null];
        }

        $claimResult = $this->claimValidator->validate($text);

        if (! $claimResult['ok']) {
            return ['ok' => false, 'error' => 'claim_rejected', 'text' => null];
        }

        return ['ok' => true, 'error' => null, 'text' => $text];
    }

    /**
     * @param  array<string, mixed>  $packet
     * @return array<string, mixed>
     */
    private function promptPayload(MarketingPost $post, array $packet): array
    {
        $settings = $packet['settings'];

        return [
            'brand' => [
                'name' => $settings->brand_name,
                'website' => $settings->website_url,
                'positioning' => $settings->positioning,
                'promise' => $settings->promise,
                'primary_cta' => $settings->primary_cta,
                'primary_cta_url' => $settings->primary_cta_url,
                'audience' => $settings->audience,
                'tone' => $settings->tone,
            ],
            'approved_product_facts' => $packet['facts'],
            'forbidden_claims' => $packet['forbidden'],
            'content_pillars' => $packet['pillars'],
            'requested_pillar' => $packet['requested_pillar'],
            'content_type' => $post->content_type,
            'topic_hint' => $post->topic,
            'title_hint' => $post->internal_title,
            'admin_idea' => $post->prompt_snapshot['admin_idea'] ?? null,
            'target_platforms' => $post->targetPlatformValues(),
            'platform_guidance' => $this->platformGuidance($post->targetPlatformValues()),
            'recent_topics' => $packet['recent']['topics'],
            'recent_titles' => $packet['recent']['titles'],
            'recent_blog_titles' => $packet['recent']['blog_titles'],
        ];
    }

    /**
     * @param  array<int, string>  $platforms
     * @return array<string, array<string, mixed>>
     */
    private function platformGuidance(array $platforms): array
    {
        $guidance = [];

        foreach ($platforms as $value) {
            $platform = MarketingPlatform::tryFrom($value);

            if ($platform === null) {
                continue;
            }

            $guidance[$value] = [
                'label' => $platform->label(),
                'text_limit' => $platform->textLimit(),
                'hashtags' => $platform->hashtagGuidance(),
                'requires_media' => $platform->requiresMedia(),
                'supports_first_comment' => $platform->supportsFirstComment(),
            ];
        }

        return $guidance;
    }

    /**
     * @param  array<string, mixed>  $structured
     * @param  array<string, mixed>  $packet
     */
    private function persist(MarketingPost $post, array $structured, string $provider, string $model, array $packet): void
    {
        $pillar = MarketingContentPillar::query()->where('key', $structured['pillar'] ?? '')->first()
            ?? $post->pillar;

        $variants = [];

        foreach ((array) ($structured['variants'] ?? []) as $variant) {
            if (! is_array($variant) || blank($variant['platform'] ?? null)) {
                continue;
            }

            $platform = MarketingPlatform::fromBundle((string) $variant['platform']);

            if ($platform === null) {
                continue;
            }

            $variants[$platform->value] = $variant;
        }

        $post->forceFill([
            'internal_title' => (string) $structured['internal_title'],
            'topic' => (string) ($structured['hook'] ?? $structured['internal_title']),
            'content_pillar_id' => $pillar?->getKey(),
            'content_type' => MarketingContentType::tryFrom((string) $structured['content_type'])?->value
                ?? (string) $structured['content_type'],
            'core_copy' => (string) $structured['core_message'],
            'cta_text' => (string) ($structured['cta'] ?? ''),
            'cta_url' => $this->resolveCtaUrl($structured, $packet),
            'hashtags' => array_values(array_filter((array) ($structured['hashtags'] ?? []), 'is_string')),
            'generation_provider' => $provider,
            'generation_model' => $model,
            'prompt_snapshot' => [
                'pillar' => $structured['pillar'] ?? null,
                'image_concept' => $structured['image_concept'] ?? null,
                'image_alt_text' => $structured['image_alt_text'] ?? null,
                'admin_idea' => $post->prompt_snapshot['admin_idea'] ?? null,
            ],
            'status' => $post->status === MarketingPostStatus::PUBLISHED->value
                ? $post->status
                : MarketingPostStatus::READY->value,
            'failure_reason' => null,
        ])->save();

        $this->variantBuilder->sync(
            $post->refresh(),
            $variants,
            $this->nullableString($structured['image_alt_text'] ?? null),
        );
    }

    /**
     * @param  array<string, mixed>  $structured
     * @param  array<string, mixed>  $packet
     */
    private function resolveCtaUrl(array $structured, array $packet): ?string
    {
        $candidate = $this->nullableString($structured['cta_url'] ?? null);
        $fallback = $this->nullableString($packet['settings']->primary_cta_url ?? null)
            ?? $this->nullableString($packet['settings']->website_url ?? null);

        foreach ([$candidate, $fallback] as $url) {
            if ($url !== null && filter_var($url, FILTER_VALIDATE_URL)) {
                return $url;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $structured
     * @return array<int, string>
     */
    private function validateStructure(array $structured): array
    {
        $errors = [];

        foreach (['internal_title', 'pillar', 'content_type', 'hook', 'core_message', 'cta', 'hashtags', 'image_concept', 'image_alt_text', 'variants'] as $key) {
            if (! array_key_exists($key, $structured)) {
                $errors[] = 'missing:'.$key;
            }
        }

        if (! is_array($structured['variants'] ?? null) || $structured['variants'] === []) {
            $errors[] = 'missing:variants';
        }

        if (! is_array($structured['hashtags'] ?? null)) {
            $errors[] = 'invalid:hashtags';
        }

        return $errors;
    }

    /**
     * @param  array<string, mixed>  $structured
     */
    private function flatten(array $structured): string
    {
        $parts = [
            (string) ($structured['internal_title'] ?? ''),
            (string) ($structured['hook'] ?? ''),
            (string) ($structured['core_message'] ?? ''),
            (string) ($structured['cta'] ?? ''),
        ];

        foreach ((array) ($structured['variants'] ?? []) as $variant) {
            if (is_array($variant)) {
                $parts[] = (string) ($variant['text'] ?? '');
            }
        }

        return implode("\n", array_filter($parts));
    }

    /**
     * @return array<string, mixed>|null
     */
    private function decode(string $content): ?array
    {
        $decoded = json_decode($content, true);

        if (is_array($decoded)) {
            return $decoded;
        }

        // Single-envelope normalization: some providers wrap the JSON.
        if (preg_match('/\{.*\}/s', $content, $matches) === 1) {
            $decoded = json_decode($matches[0], true);

            if (is_array($decoded)) {
                return $decoded;
            }
        }

        return null;
    }

    /**
     * @param  array<int, string>  $violations
     * @return array{ok: bool, error: string, violations: array<int, string>, attempts: int}
     */
    private function failure(MarketingPost $post, string $error, array $violations): array
    {
        $post->forceFill([
            'status' => MarketingPostStatus::NEEDS_ATTENTION->value,
            'failure_reason' => $error,
        ])->save();

        return ['ok' => false, 'error' => $error, 'violations' => array_values($violations), 'attempts' => 1];
    }

    private function nullableString(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    public static function systemPrompt(): string
    {
        return implode("\n", array_merge([
            'You are the Greplio corporate marketing copywriter.',
            'Greplio is an AI Google reputation and growth manager for multi-location businesses.',
            'Write clear, credible, practical, professional, human content. No AI hype.',
            'Never invent statistics, studies, customer testimonials, case studies or outcomes.',
            'Only use the approved product facts supplied.',
            "Never imply Greplio connects Facebook, Instagram, TikTok, YouTube or Snapchat for customers; Greplio's customer social scope is Google Business Profile.",
            'Illustrative scenarios are allowed only when explicitly labelled "Illustrative example".',
            'Return one JSON object that matches the supplied schema exactly.',
        ], MarketingContentGuardrails::promptLines()));
    }

    public static function repairSystemPrompt(): string
    {
        return implode("\n", array_merge([
            'You repair Greplio corporate marketing copy that failed compliance review.',
            'Return the SAME JSON object with the same topic, pillar, platforms and structure, but remove or rewrite only the claims listed in "violations".',
            'Preserve everything already compliant. Do not add new claims, statistics, outcomes or products.',
            'Return one JSON object that matches the supplied schema exactly.',
        ], MarketingContentGuardrails::promptLines()));
    }

    public static function rewriteSystemPrompt(): string
    {
        return implode("\n", [
            'You improve Greplio corporate marketing copy.',
            'Keep the same factual grounding; never add claims, statistics or outcomes.',
            'Return one JSON object that matches the supplied schema exactly.',
            'Brand voice: clear, credible, practical, useful, professional, direct, human.',
        ]);
    }

    /**
     * @param  array<int, string>  $targets
     * @return array<string, mixed>
     */
    public function responseSchema(array $targets = []): array
    {
        $platformEnum = array_values(array_unique(array_merge(
            array_map(
                static fn (string $value): string => MarketingPlatform::tryFrom($value)?->bundlePlatform() ?? $value,
                $targets,
            ),
            array_map(
                static fn (MarketingPlatform $platform): string => $platform->bundlePlatform(),
                MarketingPlatform::cases(),
            ),
        )));

        return [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => [
                'internal_title', 'pillar', 'content_type', 'hook', 'core_message',
                'cta', 'cta_url', 'hashtags', 'image_concept', 'image_alt_text', 'variants',
            ],
            'properties' => [
                'internal_title' => ['type' => 'string'],
                'pillar' => ['type' => 'string'],
                'content_type' => ['type' => 'string', 'enum' => array_keys(MarketingContentType::options())],
                'hook' => ['type' => 'string'],
                'core_message' => ['type' => 'string'],
                'cta' => ['type' => 'string'],
                'cta_url' => ['type' => 'string'],
                'hashtags' => ['type' => 'array', 'items' => ['type' => 'string']],
                'image_concept' => ['type' => 'string'],
                'image_alt_text' => ['type' => 'string'],
                'variants' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'required' => ['platform', 'text', 'title', 'description', 'first_comment'],
                        'properties' => [
                            'platform' => ['type' => 'string', 'enum' => $platformEnum],
                            'text' => ['type' => 'string'],
                            'title' => ['type' => 'string'],
                            'description' => ['type' => 'string'],
                            'first_comment' => ['type' => 'string'],
                        ],
                    ],
                ],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function rewriteSchema(): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['text'],
            'properties' => [
                'text' => ['type' => 'string'],
            ],
        ];
    }
}
