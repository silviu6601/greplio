<?php

namespace App\Services\Greplio\ContentIdeas;

use App\Constants\GreplioAiTask;
use App\Models\ContentIdea;
use App\Models\Location;
use App\Services\Greplio\Ai\GreplioAiException;
use App\Services\Greplio\Ai\GreplioAiRouter;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Step 29A — the canonical Content Strategist.
 *
 * Deterministic code supplies only grounded business signals; the configured
 * model (GreplioAiRouter, DEV: deepseek / deepseek-v4-pro) decides what this
 * business should publish next. The engine enforces the bounded vocabulary,
 * the small active set and the repetition rules, then materializes the result.
 *
 * It never writes final Facebook/Google copy: strategy and platform
 * copywriting stay separate workflows.
 */
class ContentOpportunityIntelligenceEngine
{
    public const PROMPT_VERSION = ContentOpportunityFactsBuilder::PROMPT_VERSION;

    /** @var array<string, mixed> */
    private array $materialization = [];

    /** @var array<string, mixed>|null */
    private ?array $rawStructured = null;

    public function __construct(
        private readonly GreplioAiRouter $router,
        private readonly ContentOpportunityFactsBuilder $facts,
        private readonly ContentOpportunityMaterializer $materializer,
    ) {}

    public function analyze(Location $location, bool $persist = true): ContentOpportunityResult
    {
        $context = $this->facts->build($location);

        $meta = [
            'prompt_version' => self::PROMPT_VERSION,
            'context_fingerprint' => $context['fingerprint'],
        ];

        try {
            $response = $this->router->run(
                GreplioAiTask::CONTENT_OPPORTUNITY,
                [
                    'system' => $this->systemPrompt(),
                    'prompt' => json_encode([
                        'task' => 'Decide what this business should publish next. Return JSON only.',
                        'verified_context' => $context['facts'],
                        'source_warnings' => $context['warnings'],
                        'recent_content_history' => $this->materializer->recentTopics($location),
                        'vocabulary' => [
                            'priority' => [
                                ContentOpportunityResult::PRIORITY_POST_NEXT,
                                ContentOpportunityResult::PRIORITY_GOOD_IDEA,
                            ],
                            'freshness' => [
                                ContentIdea::FRESHNESS_TIME_SENSITIVE,
                                ContentIdea::FRESHNESS_EVERGREEN,
                            ],
                        ],
                        'limits' => [
                            'max_ideas' => ContentOpportunityResult::MAX_IDEAS,
                            'max_post_next' => 1,
                            'key_points_min' => 2,
                            'key_points_max' => 4,
                        ],
                    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                ],
                [
                    'structured' => true,
                    'schema_name' => 'content_opportunity',
                    'schema' => $this->schema(),
                    'max_output_tokens' => $this->maxOutputTokens(),
                ] + $this->reasoningOptions(),
            );

            $parsed = $response->structured;

            if (! is_array($parsed)) {
                throw new \RuntimeException('content_opportunity_empty_structured_output');
            }

            $this->rawStructured = $parsed;

            $result = ContentOpportunityResult::fromStructured($parsed, $meta + [
                'provider' => $response->provider,
                'model' => $response->model,
                'input_tokens' => $response->inputTokens,
                'output_tokens' => $response->outputTokens,
                'latency_ms' => $response->latencyMs,
            ]);
        } catch (Throwable $exception) {
            Log::warning('greplio.content_ideas.failed', [
                'tenant_id' => $location->tenant_id,
                'location_id' => $location->id,
                'exception_class' => $exception::class,
                'exception_message' => $exception->getMessage(),
            ]);

            $reason = $exception instanceof GreplioAiException
                ? $exception->errorCategory
                : $exception->getMessage();

            $result = ContentOpportunityResult::failed($reason, $meta);
        }

        if (! $persist) {
            return $result;
        }

        $this->materialization = $this->materializer->materialize($location, $result, $meta + [
            'provider' => $result->meta['provider'] ?? null,
            'model' => $result->meta['model'] ?? null,
            'context_fingerprint' => $context['fingerprint'],
            'facts_context' => $context,
        ]);

        /*
         * Step 34B — remember an intentional MONITORING outcome so an unchanged
         * context is not re-generated on every scheduled run.
         */
        app(ContentOpportunityPoolService::class)->markAnalyzed($location, $context['fingerprint']);

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    public function lastMaterialization(): array
    {
        return $this->materialization;
    }

    /**
     * The exact structured payload the model returned, kept for the shadow
     * artifact. Nothing in the customer workflow reads it.
     *
     * @return array<string, mixed>|null
     */
    public function lastRawStructured(): ?array
    {
        return $this->rawStructured;
    }

    private function systemPrompt(): string
    {
        return implode("\n", [
            "You are Greplio's Content Strategist.",
            'Decide what this business should publish next.',
            'Prefer useful, timely, specific content grounded in real business signals.',
            'Avoid generic filler, repeated topics, invented services/offers/events, SEO clichés, and posts created only to fill a calendar.',
            'Use only the supplied verified context.',
            'If there is no strong idea, do not invent one.',
            '',
            'Rules:',
            '- Return at most 3 ideas: exactly one priority POST_NEXT when a genuinely strong idea exists, the rest GOOD_IDEA.',
            '- Each idea must be specific to this business and this location, not interchangeable with any other business in the same category.',
            '- The reader must gain something: a useful answer, a piece of practical knowledge, or a fair picture of what this place is really like.',
            '- Never make the address, opening hours, a "find us" note, a thank-you note or a "we exist" announcement the subject of an idea.',
            '- Nothing may restate a topic in recent_content_history: recent content, used ideas and dismissed ideas are off the table.',
            '- Never invent services, offers, events, staff, products, prices, awards or business history. If a fact is not in verified_context or recent_content_history, it does not exist.',
            '- verified_context.business.primary_category tells you what kind of business this is. When the verified signals are thin (few reviews, no services, a short description), use that category to propose general education or a common customer question and label its evidence_basis "Evergreen education". General education must stay general: describe what is true for this kind of business, never a specific treatment, product, price, diagnosis or result of this business.',
            '- Never turn a complaint or negative review into a promotional claim.',
            '- Never use fear, urgency, exaggerated consequences or medical claims to make an idea compelling.',
            '- Never claim a rush, deadline, shortage or time pressure (for example a year-end rush, a booked-out season or "before prices rise") unless that exact fact is in verified_context. When the real reason is simply the season or routine prevention, say that instead.',
            '- suggested_visual must describe a real, photographable subject for this business, not a stock concept.',
            '- key_points must be 2-4 short points the post should cover; they are a brief, not finished copy.',
            '- evidence_basis must name the plain-language source of each idea (for example "Recent customer reviews", "Your website", "Local event", "Business profile", "Seasonal opportunity", "Evergreen education", "Your own business information").',
            '- A why_now must be a real, current business reason: a recurring review theme with several supporting reviews, a recurring customer issue, a verified service or attribute, a customer-approved source, a dated local event, or the audience language already measured for this location.',
            '- The absence of content is never a why_now. Never write "we have not posted recently", "no posts yet", "no recent posts cover this", or "keep the page active" as the reason to publish.',
            '- Evergreen education alone, the business category alone, or a guessed seasonal connection is not enough: when the verified signals are weak, return an empty ideas array. An honest "nothing worth publishing right now" is a valid answer and is preferred over filler.',
            '- Never claim or imply that publishing a post will improve rankings, visibility or position in search.',
            '- freshness is TIME_SENSITIVE only when the idea genuinely depends on a date, season or upcoming local event; otherwise EVERGREEN.',
            '- Write in plain customer language. Never mention AI, providers, prompts or internal wording.',
            '',
            'Output: an ideas array with title, why_now, content_angle, key_points, suggested_visual, evidence_basis, freshness and priority.',
        ]);
    }

    /**
     * The exact prompt contract, exposed for the forensic artifact.
     *
     * @return array<string, mixed>
     */
    public function promptForArtifact(): array
    {
        $provider = (string) config('services.greplio.ai_manager.provider', '');

        return [
            'prompt_version' => self::PROMPT_VERSION,
            'system' => $this->systemPrompt(),
            'output_schema' => $this->schema(),
            'provider_routing' => [
                'note' => 'Provider and model come from services.greplio.ai_manager configuration, never from this engine.',
                'task' => GreplioAiTask::CONTENT_OPPORTUNITY,
                'configured_provider' => $provider,
                'configured_model' => config("services.greplio.ai_manager.providers.{$provider}.model"),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function schema(): array
    {
        $idea = [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => [
                'idea_key',
                'title',
                'why_now',
                'content_angle',
                'key_points',
                'suggested_visual',
                'evidence_basis',
                'freshness',
                'priority',
            ],
            'properties' => [
                'idea_key' => ['type' => 'string', 'description' => 'Short stable kebab-case key for this topic.'],
                'title' => ['type' => 'string'],
                'why_now' => ['type' => 'string'],
                'content_angle' => ['type' => 'string'],
                'key_points' => [
                    'type' => 'array',
                    'minItems' => 2,
                    'maxItems' => 4,
                    'items' => ['type' => 'string'],
                ],
                'suggested_visual' => ['type' => 'string'],
                'evidence_basis' => [
                    'type' => 'array',
                    'minItems' => 1,
                    'maxItems' => 5,
                    'items' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        /*
                         * Strict structured output requires every property to
                         * be listed here; an optional value is expressed as a
                         * nullable type instead.
                         */
                        'required' => ['label', 'detail'],
                        'properties' => [
                            'label' => ['type' => 'string'],
                            'detail' => ['type' => ['string', 'null']],
                        ],
                    ],
                ],
                'freshness' => ['type' => 'string', 'enum' => [ContentIdea::FRESHNESS_TIME_SENSITIVE, ContentIdea::FRESHNESS_EVERGREEN]],
                'priority' => ['type' => 'string', 'enum' => [ContentOpportunityResult::PRIORITY_POST_NEXT, ContentOpportunityResult::PRIORITY_GOOD_IDEA]],
            ],
        ];

        return [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['ideas'],
            'properties' => [
                'ideas' => [
                    'type' => 'array',
                    'maxItems' => ContentOpportunityResult::MAX_IDEAS,
                    'items' => $idea,
                ],
            ],
        ];
    }

    private function maxOutputTokens(): int
    {
        return (int) Arr::get(
            config('services.greplio.ai_manager.tasks', []),
            GreplioAiTask::CONTENT_OPPORTUNITY.'.max_output_tokens',
            6000,
        );
    }

    /**
     * @return array<string, string>
     */
    private function reasoningOptions(): array
    {
        $effort = (string) Arr::get(
            config('services.greplio.ai_manager.tasks', []),
            GreplioAiTask::CONTENT_OPPORTUNITY.'.reasoning_effort',
            '',
        );

        return $effort === '' ? [] : ['reasoning_effort' => $effort];
    }
}
