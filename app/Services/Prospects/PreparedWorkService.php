<?php

namespace App\Services\Prospects;

use App\Models\AiBrainFeature;
use App\Services\AiBrain\AiBrainException;
use App\Services\AiBrain\AiProviderRouter;
use App\Services\AiBrain\BudgetGuard;
use App\Services\AiBrain\PromptRegistryService;
use Illuminate\Support\Str;
use Throwable;

/**
 * Builds evidence-backed prepared work for connected audits.
 *
 * The primary path uses the Admin AI Brain (profile_optimisation /
 * prepared_work_generation) to draft descriptions, services, posts,
 * photography and review growth guidance from validated business evidence.
 * Deterministic templates are retained only as a conservative fallback.
 */
class PreparedWorkService
{
    private ?string $rejection = null;

    public function __construct(
        private readonly AiProviderRouter $router,
        private readonly PromptRegistryService $prompts,
        private readonly BudgetGuard $aiBudgets,
    ) {}

    /**
     * @param  array<string, mixed>  $authorizedProfile
     * @param  array<string, mixed>|null  $publicObservation
     * @param  array<string, mixed>  $comprehensive
     * @return array<string, mixed>
     */
    public function build(array $authorizedProfile, ?array $publicObservation, array $comprehensive, array $market = []): array
    {
        $fallback = $this->deterministicBuild($authorizedProfile);
        $feature = AiBrainFeature::query()->where('key', 'profile_optimisation')->first();
        $prompt = $feature === null ? null : $this->prompts->activeFor($feature, 'prepared_work_generation');

        if ($feature === null || $prompt === null || ! config('services.ai_brain.enabled', true)) {
            return ['mode' => 'deterministic', 'reason' => 'prompt_unavailable', ...$fallback];
        }

        $grounding = $this->grounding($authorizedProfile, $publicObservation, $comprehensive, $market);
        $parts = $this->prompts->composeParts($prompt, [
            'business_name' => (string) ($grounding['name'] ?? ''),
            'business_facts' => json_encode($grounding, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);
        $provider = (string) data_get($prompt->model_settings, 'provider', config('services.ai_brain.generation_provider', 'deepseek'));
        $model = data_get($prompt->model_settings, 'model', config('services.ai_brain.generation_model'));
        $maxOutputTokens = max(3000, (int) config('services.ai_brain.generation_max_output_tokens', 3000));
        $reservation = null;

        try {
            $result = null;

            for ($attempt = 1; $attempt <= 2; $attempt++) {
                $tokens = $attempt === 1 ? $maxOutputTokens : (int) round($maxOutputTokens * 1.6);
                $reservation = $this->aiBudgets->reserve(
                    $feature,
                    'prepared_work_generation',
                    $provider,
                    is_string($model) ? $model : null,
                    $tokens,
                    projectedInputTokens: 5000,
                    operationCap: (float) config('services.prospect_intelligence.prepared_work_ai_cost_limit_usd', 0.15),
                );

                try {
                    $result = $this->router->run(
                        $provider,
                        is_string($model) ? $model : null,
                        ['instructions' => $parts['system'], 'prompt' => $parts['user']],
                        [
                            'schema' => PreparedWorkSchemas::generation(),
                            'schema_name' => 'prepared_work_generation',
                            'max_output_tokens' => $tokens,
                            'reasoning_effort' => 'low',
                            'timeout' => 90,
                        ],
                    );
                    $this->aiBudgets->settleSuccess($reservation, $result);

                    break;
                } catch (AiBrainException $exception) {
                    $this->aiBudgets->settleFailure($reservation, $exception);
                    $reservation = null;

                    if ($attempt === 2 || ! in_array($exception->category, ['empty_response', 'invalid_response'], true)) {
                        throw $exception;
                    }
                }
            }

            $prepared = $this->validateAdaptive((array) $result->structured, $grounding);

            if ($prepared === null) {
                return ['mode' => 'deterministic', 'reason' => 'invalid_adaptive_output', 'detail' => $this->rejection, ...$fallback];
            }

            return [
                'mode' => 'adaptive',
                ...$prepared,
                'intelligence' => [
                    'prompt_id' => $prompt->getKey(),
                    'prompt_version' => $prompt->version,
                    'provider' => $result->provider,
                    'model' => $result->model,
                    'input_tokens' => $result->inputTokens,
                    'output_tokens' => $result->outputTokens,
                    'estimated_cost' => $result->estimatedCost,
                ],
            ];
        } catch (Throwable $exception) {
            if ($reservation !== null) {
                $this->aiBudgets->settleFailure($reservation, $exception);
            }

            return [
                'mode' => 'deterministic',
                'reason' => $exception instanceof AiBrainException ? $exception->category : 'unknown_error',
                ...$fallback,
            ];
        }
    }

    /**
     * Public audits have no authorized profile. Treat the public observation
     * as the only business source so prepared work stays conservative and every
     * website/category-derived offering is marked needs_confirmation.
     *
     * @param  array<string, mixed>  $business
     * @param  array<string, mixed>  $comprehensive
     * @return array<string, mixed>
     */
    public function buildPublic(array $business, array $comprehensive, array $market = []): array
    {
        $syntheticProfile = [
            'business_name' => (string) ($business['business_name'] ?? ''),
            'primary_category' => ['displayName' => (string) ($business['category'] ?? '')],
            'address' => (string) ($business['address'] ?? ''),
            'phone' => (string) ($business['phone'] ?? ''),
            'website' => (string) ($business['website'] ?? ''),
            'service_items' => collect((array) ($business['services'] ?? []))
                ->filter(fn ($item): bool => is_array($item) && filled($item['title'] ?? null))
                ->map(fn (array $item): array => ['name' => mb_substr((string) $item['title'], 0, 80)])
                ->unique('name')
                ->take(20)
                ->values()
                ->all(),
        ];

        if (! config('services.prospect_intelligence.ai_enabled', false)) {
            return ['mode' => 'deterministic', 'reason' => 'public_ai_disabled', ...$this->deterministicBuild($syntheticProfile)];
        }

        return $this->build($syntheticProfile, $business, $comprehensive, $market);
    }

    /**
     * @param  array<string, mixed>  $authorizedProfile
     * @return array<string, mixed>
     */
    private function deterministicBuild(array $authorizedProfile): array
    {
        $name = (string) data_get($authorizedProfile, 'business_name', '');
        $category = (string) data_get($authorizedProfile, 'primary_category.displayName', data_get($authorizedProfile, 'primary_category.name', ''));
        $locality = $this->locality($authorizedProfile);
        $services = $this->services($authorizedProfile);

        return [
            'no_material_content' => $services === [] && $category === '',
            'description' => $this->description($name, $category, $locality, $services),
            'services' => $this->serviceDrafts($services),
            'categories' => $this->categories($category),
            'attributes' => $this->attributes($authorizedProfile),
            'google_posts' => [],
            'photo_shot_list' => $this->photoShotList($category),
            'review_growth_plan' => $this->reviewGrowthPlan(),
            'confirmation_requests' => $this->fallbackConfirmationRequests($services),
        ];
    }

    /**
     * @param  array<string, mixed>  $authorizedProfile
     * @param  array<string, mixed>|null  $publicObservation
     * @param  array<string, mixed>  $comprehensive
     * @return array<string, mixed>
     */
    /**
     * @param  array{country?: string, language?: string, keywords?: array<int, string>, understanding?: array<string, mixed>}  $market
     */
    private function grounding(array $authorizedProfile, ?array $publicObservation, array $comprehensive, array $market = []): array
    {
        $category = (string) data_get($authorizedProfile, 'primary_category.displayName', data_get($authorizedProfile, 'primary_category.name', ''));
        $websiteText = collect((array) data_get($comprehensive, 'website_evidence.pages', []))
            ->map(fn (array $page): string => trim((string) ($page['title'] ?? '').' '.implode(' ', (array) ($page['headings'] ?? [])).' '.mb_substr((string) ($page['text'] ?? ''), 0, 2500)))
            ->filter()
            ->implode(' ');

        return [
            'name' => (string) data_get($authorizedProfile, 'business_name', ''),
            'category' => $category,
            'locality' => $this->locality($authorizedProfile),
            'address' => $this->scalarText(data_get($authorizedProfile, 'address', '')),
            'phone' => $this->scalarText(data_get($authorizedProfile, 'phone', '')),
            'website' => $this->scalarText(data_get($authorizedProfile, 'website', '')),
            'configured_services' => $this->services($authorizedProfile),
            'service_candidates' => $this->catalogServiceCandidates($authorizedProfile),
            'available_attributes' => $this->availableAttributeNames($authorizedProfile),
            'applicable_categories' => $this->applicableCategories($authorizedProfile, $category),
            'public_observation' => [
                'description' => $this->scalarText(data_get($publicObservation, 'description', '')),
                'category' => $this->scalarText(data_get($publicObservation, 'category', '')),
            ],
            'website_text' => mb_substr($websiteText, 0, 4000),
            'market' => [
                'country' => (string) ($market['country'] ?? 'United States'),
                'output_language' => $this->languageName((string) ($market['language'] ?? 'en')),
            ],
            'validated_search_focus' => array_values(array_slice((array) ($market['keywords'] ?? []), 0, 5)),
            'business_understanding' => $this->understandingFacts((array) ($market['understanding'] ?? [])),
            'additional_categories' => array_values(array_slice(array_map('strval', (array) data_get($publicObservation, 'additional_categories', [])), 0, 6)),
            'google_rating' => data_get($publicObservation, 'rating'),
            'google_review_count' => data_get($publicObservation, 'review_count'),
        ];
    }

    /**
     * Evidence-backed business understanding for the copywriter. Unknown
     * dimensions are omitted; hypotheses stay labelled as such.
     *
     * @param  array<string, mixed>  $dimensions
     * @return array<string, array{status: string, value: mixed}>
     */
    private function understandingFacts(array $dimensions): array
    {
        $facts = [];

        foreach (['services_products', 'business_model', 'differentiators', 'target_customers'] as $key) {
            $dimension = (array) ($dimensions[$key] ?? []);
            $status = (string) ($dimension['status'] ?? 'unknown');
            $value = $dimension['value'] ?? null;

            if (! in_array($status, ['confirmed_fact', 'observed_evidence', 'hypothesis'], true) || blank($value)) {
                continue;
            }

            $facts[$key] = ['status' => $status, 'value' => is_string($value) ? mb_substr($value, 0, 400) : array_slice((array) $value, 0, 12)];
        }

        return $facts;
    }

    /**
     * An existing Google description counts as offering evidence only when it
     * actually refers to this business; placeholder text about another company
     * does not.
     */
    private function descriptionIsAboutBusiness(string $name, string $description): bool
    {
        $description = mb_strtolower(Str::ascii($description));

        if (mb_strlen(trim($description)) < 60) {
            return false;
        }

        return collect(preg_split('/[^a-z0-9]+/', mb_strtolower(Str::ascii($name))) ?: [])
            ->filter(fn (string $token): bool => mb_strlen($token) >= 4)
            ->contains(fn (string $token): bool => str_contains($description, $token));
    }

    public function languageLabel(string $code): string
    {
        return $this->languageName($code);
    }

    private function languageName(string $code): string
    {
        return match (strtolower($code)) {
            'ro' => 'Romanian',
            'es' => 'Spanish',
            'de' => 'German',
            'fr' => 'French',
            'it' => 'Italian',
            'pt' => 'Portuguese',
            'nl' => 'Dutch',
            'pl' => 'Polish',
            default => 'American English',
        };
    }

    private function scalarText(mixed $value): string
    {
        if (is_string($value) || is_numeric($value)) {
            return (string) $value;
        }

        if (is_array($value)) {
            $locality = (string) ($value['locality'] ?? $value['city'] ?? '');

            if ($locality !== '') {
                return $locality;
            }

            return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '';
        }

        return '';
    }

    /**
     * @param  array<string, mixed>  $output
     * @param  array<string, mixed>  $grounding
     * @return array<string, mixed>|null
     */
    private function validateAdaptive(array $output, array $grounding): ?array
    {
        $descriptionText = $this->clean((string) data_get($output, 'description.text', ''));
        $noMaterialContent = (bool) data_get($output, 'no_material_content', false);
        $evidence = trim(implode(' ', array_filter([
            (string) ($grounding['website_text'] ?? ''),
            (string) data_get($grounding, 'public_observation.description', ''),
            implode(' ', (array) ($grounding['configured_services'] ?? [])),
        ])));

        $descriptionCheck = match (true) {
            $descriptionText === '' => null,
            mb_strlen($descriptionText) > 750 => 'too_long',
            $this->bannedClaims($descriptionText, $evidence) => 'ungrounded_claim',
            $this->internalMarker($descriptionText) => 'internal_wording',
            default => null,
        };

        if ($descriptionCheck !== null) {
            $this->rejection = "description[{$descriptionCheck}]: ".mb_substr($descriptionText, 0, 220);

            return null;
        }

        if ($descriptionText === '' && ! $noMaterialContent && (array) data_get($output, 'confirmation_requests', []) === []) {
            return null;
        }

        $configured = collect((array) ($grounding['configured_services'] ?? []))
            ->map(fn ($service): string => mb_strtolower(trim((string) $service)))
            ->filter()
            ->values();
        $candidates = collect((array) ($grounding['service_candidates'] ?? []))
            ->map(fn ($service): string => mb_strtolower(trim((string) $service)))
            ->filter()
            ->values();
        $applicableCategories = collect((array) ($grounding['applicable_categories'] ?? []))
            ->map(fn ($categoryName): string => mb_strtolower(trim((string) $categoryName)))
            ->filter()
            ->values();
        $category = mb_strtolower(trim((string) ($grounding['category'] ?? '')));
        $websiteText = mb_strtolower((string) ($grounding['website_text'] ?? ''));
        $attributeNames = collect((array) ($grounding['available_attributes'] ?? []))
            ->map(fn ($attribute): string => mb_strtolower(trim((string) $attribute)))
            ->filter()
            ->values();

        $hasOfferingEvidence = $configured->isNotEmpty() || $candidates->isNotEmpty() || trim($websiteText) !== ''
            || $this->descriptionIsAboutBusiness((string) ($grounding['name'] ?? ''), (string) data_get($grounding, 'public_observation.description', ''));

        $services = collect((array) data_get($output, 'services', []))
            ->map(function (array $service) use ($configured, $candidates, $category, $websiteText, $evidence): ?array {
                $name = $this->clean((string) ($service['name'] ?? ''));

                if ($name === '') {
                    return null;
                }

                $normalized = mb_strtolower($name);

                if (preg_match('/\b(book(ing)?|appointments?|reserv\w*|scheduling|contact us|call us|payment|parking|wi-?fi|rezerv\w*|programar\w*)\b/u', $normalized) === 1) {
                    return null;
                }

                $isConfigured = $configured->contains(fn (string $known): bool => $normalized === $known
                    || str_contains($normalized, $known) || str_contains($known, $normalized));
                $isCatalogCandidate = $candidates->contains(fn (string $known): bool => $normalized === $known
                    || str_contains($normalized, $known) || str_contains($known, $normalized));
                $isWebsiteSupported = str_contains($websiteText, $normalized);
                $isCategorySupported = $category !== '' && str_contains($category, $normalized);

                if (! $isConfigured && ! $isCatalogCandidate && ! $isWebsiteSupported && ! $isCategorySupported) {
                    return null;
                }

                $description = $this->clean((string) ($service['description'] ?? ''));

                if ($this->bannedClaims($description, $evidence) || $this->internalMarker($description)) {
                    $description = '';
                }

                if ($description === '') {
                    return [
                        'name' => $name,
                        'description' => '',
                        'status' => 'needs_confirmation',
                    ];
                }

                return [
                    'name' => $name,
                    'description' => $description,
                    'status' => $isConfigured ? 'ready_for_approval' : 'needs_confirmation',
                ];
            })
            ->filter()
            ->take(6)
            ->values()
            ->all();

        $attributes = collect((array) data_get($output, 'attributes', []))
            ->filter(fn (array $attribute): bool => $attributeNames->contains(mb_strtolower(trim((string) ($attribute['name'] ?? '')))))
            ->map(fn (array $attribute): array => [
                'name' => $this->clean((string) ($attribute['name'] ?? '')),
                'value' => (bool) ($attribute['value'] ?? true),
                'status' => 'needs_confirmation',
            ])
            ->take(8)
            ->values()
            ->all();

        $posts = collect((array) data_get($output, 'google_posts', []))
            ->map(function (array $post) use ($evidence): ?array {
                $title = $this->clean((string) ($post['title'] ?? ''));
                $body = $this->clean((string) ($post['body'] ?? ''));

                if ($title === '' || $body === '' || $this->bannedClaims($title.' '.$body, $evidence) || $this->internalMarker($title.' '.$body)) {
                    return null;
                }

                return [
                    'title' => $title,
                    'body' => $body,
                    'status' => $this->clean((string) ($post['status'] ?? 'needs_confirmation')),
                ];
            })
            ->filter()
            ->take(3)
            ->values()
            ->all();

        $shots = collect((array) data_get($output, 'photo_shot_list', []))
            ->map(fn (mixed $shot): ?string => $this->clean((string) $shot))
            ->filter(fn (string $shot): bool => $shot !== '' && ! $this->bannedClaims($shot))
            ->take(6)
            ->values()
            ->all();

        $steps = collect((array) data_get($output, 'review_growth_plan.steps', []))
            ->map(fn (mixed $step): ?string => $this->clean((string) $step))
            ->filter(fn (string $step): bool => $step !== ''
                && ! $this->bannedClaims($step)
                && ! $this->reviewSolicitationPolicyViolation($step))
            ->take(5)
            ->values()
            ->all();

        $confirmationRequests = collect((array) data_get($output, 'confirmation_requests', []))
            ->map(function (array $request): ?array {
                $topic = $this->clean((string) ($request['topic'] ?? ''));
                $question = $this->clean((string) ($request['question'] ?? ''));

                if ($topic === '' || $question === '') {
                    return null;
                }

                return ['topic' => $topic, 'question' => $question];
            })
            ->filter()
            ->take(6)
            ->values()
            ->all();

        return [
            'no_material_content' => $noMaterialContent,
            'description' => [
                'text' => $hasOfferingEvidence ? $descriptionText : '',
                'status' => $hasOfferingEvidence
                    ? $this->clean((string) data_get($output, 'description.status', 'needs_confirmation'))
                    : 'needs_confirmation',
                'evidence' => $this->clean((string) data_get($output, 'description.evidence', '')),
            ],
            'services' => $services,
            'categories' => [
                'primary' => $category !== '' ? $category : null,
                'secondary' => array_values(array_slice(collect((array) data_get($output, 'categories.secondary', []))
                    ->map(fn (mixed $item): ?string => $this->clean((string) $item))
                    ->filter(fn (?string $item): bool => $item !== null
                        && $applicableCategories->contains(fn (string $allowed): bool => $item !== '' && $this->normalizeCategory($item) === $this->normalizeCategory($allowed)))
                    ->all(), 0, 3)),
            ],
            'attributes' => $attributes,
            'google_posts' => $posts,
            'photo_shot_list' => $shots,
            'review_growth_plan' => ['steps' => $steps, 'status' => 'ready_for_approval'],
            'confirmation_requests' => $confirmationRequests,
        ];
    }

    /**
     * Superlatives, guarantees, prices and promotions are never allowed. Factual
     * attribute claims (licences, founding years, 24/7, free offers) are allowed
     * only when the exact term or year appears in the verified evidence.
     */
    private function bannedClaims(string $text, string $evidence = ''): bool
    {
        $lower = mb_strtolower($text);

        if (preg_match('/\b(guaranteed?|best|#1|number one|top rated|award-winning|discount|limited time|special offer|promo)\b/u', $lower) === 1
            || preg_match('/[$€£]\s?\d/u', $text) === 1
            || preg_match('/\b\d+\s*% off\b/u', $lower) === 1) {
            return true;
        }

        $evidenceLower = mb_strtolower($evidence);

        $lower = (string) preg_replace_callback(
            '/\b(?:since|established|est\.)\s+((?:19|20)\d{2})\b/u',
            fn (array $match): string => str_contains($evidence, $match[1]) ? '' : $match[0],
            $lower,
        );

        $lower = (string) preg_replace('/\b\p{L}+-free\b/u', ' ', $lower);

        if (preg_match_all('/\b(certified|licensed|insured|award|winner|expert|specialist|qualified|established|since|est\.|24\/7|always open|free)(?=\W|$)/u', $lower, $terms) > 0) {
            foreach ($terms[1] as $term) {
                if (! preg_match('/(?<!\w)'.preg_quote($term, '/').'(?!\w)/u', $evidenceLower)) {
                    return true;
                }
            }
        }

        if (preg_match_all('/\b(?:19|20)\d{2}\b/u', $text, $years) > 0) {
            foreach ($years[0] as $year) {
                if (! str_contains($evidence, $year)) {
                    return true;
                }
            }
        }

        if (preg_match_all('/\b\d+\s*years? of experience\b/u', $lower, $experience) > 0) {
            foreach ($experience[0] as $phrase) {
                if (! str_contains($evidenceLower, $phrase)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function reviewSolicitationPolicyViolation(string $text): bool
    {
        $lower = mb_strtolower($text);
        $requestVerb = preg_match('/\b(ask|request|invite|encourage|solicit|target|ruga|cere|invit|încuraj|solicit)\w*/u', $lower) === 1;
        $sentimentSelect = preg_match('/(satisfied|happy|positive|only|best|customer who|clients who|people who|mulțum|satisfăcu|ferici|pozitiv|doar|cel mai bun|cei mai buni|experiență bună|experiență pozitivă)/u', $lower) === 1;

        return $requestVerb && $sentimentSelect;
    }

    private function internalMarker(string $text): bool
    {
        $lower = mb_strtolower($text);
        $markers = [
            'public observation',
            'audit',
            'evidence',
            'placeholder',
            'hosting text',
            'provider',
            'dataforseo',
            'google business profile audit',
            'confirm before',
            'verify before',
            'to confirm',
            'needs confirmation',
        ];

        return collect($markers)->contains(fn (string $marker): bool => str_contains($lower, $marker));
    }

    private function clean(string $value): string
    {
        $value = trim((string) preg_replace('/\s+/u', ' ', $value));

        return trim($value, " \t\n\r\0\x0B\"'");
    }

    /**
     * @param  array<string, mixed>  $authorizedProfile
     * @return array<int, string>
     */
    private function availableAttributeNames(array $authorizedProfile): array
    {
        return collect((array) data_get($authorizedProfile, 'available_attributes', []))
            ->merge((array) data_get($authorizedProfile, 'current_attributes', []))
            ->map(fn ($attribute): string => is_array($attribute) ? (string) ($attribute['displayName'] ?? $attribute['name'] ?? '') : (string) $attribute)
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @return array<int, string>
     */
    private function applicableCategories(array $authorizedProfile, string $primary): array
    {
        $primary = trim($primary);
        $fromValidation = collect((array) data_get($authorizedProfile, 'category_validation', []))
            ->map(fn ($category): string => is_array($category)
                ? (string) ($category['displayName'] ?? $category['name'] ?? '')
                : (string) $category)
            ->filter()
            ->values();
        $fromSecondary = collect((array) data_get($authorizedProfile, 'secondary_categories', []))
            ->map(fn ($category): string => is_array($category)
                ? (string) ($category['displayName'] ?? $category['name'] ?? '')
                : (string) $category)
            ->filter()
            ->values();

        return $fromValidation->merge($fromSecondary)
            ->push($primary)
            ->filter(fn (string $category): bool => trim($category) !== '')
            ->unique()
            ->values()
            ->all();
    }

    private function normalizeCategory(string $category): string
    {
        return preg_replace('/[^a-z0-9]+/u', ' ', mb_strtolower(trim($category))) ?? mb_strtolower(trim($category));
    }

    /**
     * @return array{text: string, status: string, evidence: string}
     */
    private function description(string $name, string $category, string $locality, array $services): array
    {
        $text = '';

        if ($name !== '' && $category !== '') {
            $location = $locality !== '' ? ' in '.$locality : '';
            $text = trim($name.' is a '.mb_strtolower($category).$location.'.');
        }

        return [
            'text' => $text,
            'status' => 'needs_confirmation',
            'evidence' => 'Category only; owner confirmation required before publishing.',
        ];
    }

    /**
     * @return array<int, array{name: string, description: string, status: string}>
     */
    private function serviceDrafts(array $services): array
    {
        return collect($services)
            ->map(fn ($service): array => [
                'name' => (string) $service,
                'description' => '',
                'status' => 'needs_confirmation',
            ])
            ->take(6)
            ->values()
            ->all();
    }

    /**
     * @param  array<int, string>  $services
     * @return array<int, array{topic: string, question: string}>
     */
    private function fallbackConfirmationRequests(array $services): array
    {
        $requests = [];

        if ($services === []) {
            $requests[] = [
                'topic' => 'Services',
                'question' => 'Which services should appear on this business profile?',
            ];
        }

        $requests[] = [
            'topic' => 'Description',
            'question' => 'Please confirm the exact business description before it is published.',
        ];

        return $requests;
    }

    /**
     * Currently configured services only. A Google service catalog entry is a
     * suggestion, not proof that the business offers that service.
     *
     * @return array<int, string>
     */
    private function services(array $authorizedProfile): array
    {
        $fromServiceItems = collect((array) data_get($authorizedProfile, 'service_items', []))
            ->map(fn ($item): string => is_array($item)
                ? (string) ($item['name'] ?? $item['title'] ?? $item['description'] ?? '')
                : (string) $item)
            ->filter()
            ->map(fn ($name): string => (string) $name)
            ->values();

        return $fromServiceItems->unique()->values()->all();
    }

    /**
     * Google predefined service candidates for the primary category. These are
     * never treated as confirmed offerings.
     *
     * @return array<int, string>
     */
    private function catalogServiceCandidates(array $authorizedProfile): array
    {
        return collect((array) data_get($authorizedProfile, 'primary_category.serviceTypes', []))
            ->pluck('displayName')
            ->filter()
            ->map(fn ($name): string => (string) $name)
            ->values()
            ->all();
    }

    /**
     * @return array{primary: ?string, secondary: array<int, string>}
     */
    private function categories(string $category): array
    {
        return [
            'primary' => $category !== '' ? $category : null,
            'secondary' => [],
        ];
    }

    /**
     * @param  array<string, mixed>  $authorizedProfile
     * @return array<int, array{name: string, value: bool, status: string}>
     */
    private function attributes(array $authorizedProfile): array
    {
        $available = collect((array) data_get($authorizedProfile, 'available_attributes', []));
        $category = (string) data_get($authorizedProfile, 'primary_category.displayName', data_get($authorizedProfile, 'primary_category.name', ''));
        $preferred = $this->preferredAttributes($category);

        return $available
            ->filter(fn (array $attribute): bool => in_array($attribute['displayName'] ?? null, $preferred, true))
            ->map(fn (array $attribute): array => [
                'name' => (string) ($attribute['displayName'] ?? ''),
                'value' => true,
                'status' => 'needs_confirmation',
            ])
            ->values()
            ->all();
    }

    /**
     * @param  array<int, string>  $services
     * @return array<int, array{title: string, body: string, status: string}>
     */
    private function googlePosts(string $name, string $category, array $services): array
    {
        $serviceNames = collect($services)->map(fn ($service): string => (string) $service)->values()->all();
        $primaryService = $serviceNames[0] ?? mb_strtolower($category);
        $secondaryService = $serviceNames[1] ?? 'your next visit';
        $archetype = $this->archetype($category);

        return [
            [
                'title' => 'Welcome to '.$name,
                'body' => 'Welcome to '.$name.', your local '.mb_strtolower($category).'. '.$this->postServiceSentence($primaryService, $archetype),
                'status' => 'ready_for_approval',
            ],
            [
                'title' => $this->postTwoTitle($archetype),
                'body' => $this->postTwoBody($name, $category, $secondaryService, $archetype),
                'status' => 'ready_for_approval',
            ],
            [
                'title' => $this->postThreeTitle($archetype),
                'body' => $this->postThreeBody($name, $primaryService, $archetype),
                'status' => 'ready_for_approval',
            ],
        ];
    }

    /**
     * @return array<int, string>
     */
    private function photoShotList(string $category): array
    {
        return match ($this->archetype($category)) {
            'healthcare' => [
                'Storefront or entrance photo that helps patients find the practice.',
                'Reception or waiting area that shows the real environment.',
                'Treatment or consultation area with no patients in frame.',
                'Team photo with a short caption introducing the people patients will meet.',
                'Before-and-after image only with written patient consent and no identifying details.',
            ],
            'food' => [
                'Storefront or entrance photo that helps customers find the business.',
                'Dining room or seating area that shows the real atmosphere.',
                'Two or three signature dishes or drinks, clearly lit, with no customers in frame.',
                'Team photo with a short caption introducing the people customers will meet.',
                'A short kitchen or preparation photo that shows care and cleanliness.',
            ],
            'beauty' => [
                'Storefront or entrance photo that helps clients find the business.',
                'Reception or salon area that shows the real environment.',
                'Treatment or service area with no clients in frame.',
                'Team photo with a short caption introducing the people clients will meet.',
                'Before-and-after image only with written client consent and no identifying details.',
            ],
            'automotive' => [
                'Storefront or workshop photo that helps customers find the business.',
                'Service bay or workshop that shows the real equipment and workspace.',
                'Waiting area that shows where customers can wait comfortably.',
                'Team photo with a short caption introducing the people customers will meet.',
                'Before-and-after repair image only with the owner’s written consent and no identifying details.',
            ],
            'lodging' => [
                'Building or entrance photo that helps guests find the property.',
                'Reception or lobby that shows the first impression guests receive.',
                'A representative guest room that accurately shows the real room.',
                'A signature amenity such as the dining area, terrace or fitness space.',
                'Team photo with a short caption introducing the people guests will meet.',
            ],
            'home_services' => [
                'Storefront or vehicle photo that helps customers recognise the business.',
                'A completed work example that shows the quality customers can expect.',
                'Team photo with a short caption introducing the people customers will meet.',
                'Equipment or service vehicle photo where it supports customer confidence.',
                'A clearly lit interior or workspace photo with no customers in frame.',
            ],
            'retail' => [
                'Storefront or entrance photo that helps customers find the business.',
                'Interior photo that shows the real layout and atmosphere.',
                'Two or three product or display photos that represent the actual range.',
                'Team photo with a short caption introducing the people customers will meet.',
                'A seasonal or new-arrival photo that keeps the profile current.',
            ],
            'professional' => [
                'Office or storefront photo that helps customers find the business.',
                'Reception or meeting area that shows the real environment.',
                'Team photo with a short caption introducing the people customers will meet.',
                'A photo of a representative workspace or project output with no client information in frame.',
                'A clearly lit entrance photo that makes the business easy to recognise.',
            ],
            default => [
                'Storefront or entrance photo that helps customers find the business.',
                'Interior or workspace photo that shows the real environment.',
                'A representative product or service photo that matches what the business actually offers.',
                'Team photo with a short caption introducing the people customers will meet.',
                'A clearly lit detail photo that helps customers recognise the business.',
            ],
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function reviewGrowthPlan(): array
    {
        return [
            'steps' => [
                'Ask genuine recent customers for honest reviews through the business\'s own review-request process.',
                'Never offer incentives, gate reviews, or post AI replies without owner approval.',
                'Respond to reviews using Greplio-drafted replies that the owner reviews and publishes.',
                'Review feedback monthly and turn common themes into service or content improvements.',
            ],
            'status' => 'ready_for_approval',
        ];
    }

    private function serviceDescription(string $name): string
    {
        return 'We offer '.mb_strtolower(trim($name)).'.';
    }

    private function postServiceSentence(string $service, string $archetype): string
    {
        return 'We offer '.mb_strtolower($service).($archetype === 'default' ? '' : ' with a personal approach').'.';
    }

    /**
     * @return array<int, string>
     */
    private function preferredAttributes(string $category): array
    {
        return match ($this->archetype($category)) {
            'healthcare' => ['Wheelchair accessible entrance', 'Appointment required', 'Accepts new patients', 'Credit cards'],
            'beauty' => ['Appointment required', 'Wheelchair accessible entrance', 'Credit cards', 'LGBTQ+ friendly'],
            'food' => ['Wheelchair accessible entrance', 'Takeout', 'Dine-in', 'Credit cards'],
            'automotive' => ['Wheelchair accessible entrance', 'Credit cards', 'Onsite services'],
            'lodging' => ['Free Wi-Fi', 'Wheelchair accessible entrance', 'Credit cards', 'Breakfast'],
            'home_services' => ['Onsite services', 'Credit cards', 'Free estimates', 'Wheelchair accessible entrance'],
            'retail' => ['In-store shopping', 'Credit cards', 'Wheelchair accessible entrance'],
            'professional' => ['Appointment required', 'Wheelchair accessible entrance', 'Online appointments'],
            default => ['Wheelchair accessible entrance', 'Credit cards'],
        };
    }

    private function postTwoTitle(string $archetype): string
    {
        return match ($archetype) {
            'healthcare', 'beauty' => 'What to expect at your appointment',
            'food' => 'What to expect when you visit',
            'lodging' => 'What to expect during your stay',
            'home_services', 'professional' => 'What to expect when you book',
            default => 'What we can help you with',
        };
    }

    private function postThreeTitle(string $archetype): string
    {
        return match ($archetype) {
            'healthcare', 'beauty' => 'Book your appointment',
            'food', 'lodging' => 'Plan your visit',
            default => 'Get in touch',
        };
    }

    private function postTwoBody(string $name, string $category, string $service, string $archetype): string
    {
        $lead = match ($archetype) {
            'healthcare', 'beauty' => 'At '.$name.' we focus on clear information and comfortable care.',
            'food' => 'At '.$name.' we keep the menu and service clear so you know what to expect.',
            'lodging' => 'At '.$name.' we keep arrival and amenities clear so your stay is easy.',
            'automotive' => 'At '.$name.' we explain the work clearly before anything is done.',
            'home_services' => 'At '.$name.' we explain the work and timing clearly before we start.',
            'professional' => 'At '.$name.' we keep next steps clear so you know what to expect.',
            default => 'At '.$name.' we keep our offer clear so you know what to expect.',
        };

        return $lead.' '.$this->postServiceSentence($service, $archetype);
    }

    private function postThreeBody(string $name, string $service, string $archetype): string
    {
        return match ($archetype) {
            'healthcare', 'beauty' => 'Planning a visit? Contact '.$name.' to ask about '.mb_strtolower($service).' and find a time that suits you.',
            'food', 'lodging' => 'Planning a visit? Contact '.$name.' to ask about '.mb_strtolower($service).' and check current availability.',
            default => 'Contact '.$name.' to ask about '.mb_strtolower($service).' and how the business can help you.',
        };
    }

    private function archetype(string $category): string
    {
        $value = mb_strtolower(trim($category));

        if ($value === '') {
            return 'default';
        }

        $patterns = [
            'healthcare' => ['dental', 'dentist', 'doctor', 'clinic', 'medical', 'health', 'physio', 'chiropractor', 'veterinary', 'pharmacy', 'optometrist', 'orthodont', 'pediatric'],
            'beauty' => ['salon', 'spa', 'barber', 'hair', 'beauty', 'nail', 'esthetic', 'cosmetic'],
            'food' => ['restaurant', 'cafe', 'coffee', 'bar', 'bakery', 'pizzeria', 'diner', 'bistro', 'pub', 'grill', 'food'],
            'automotive' => ['automotive', 'auto repair', 'car repair', 'mechanic', 'collision', 'tire', 'transmission', 'muffler', 'brake', 'oil change', 'detailing', 'dealership', 'garage'],
            'lodging' => ['hotel', 'motel', 'hostel', 'inn', 'resort', 'bed and breakfast', 'guest house', 'guesthouse'],
            'home_services' => ['hvac', 'plumber', 'plumbing', 'electrician', 'contractor', 'roofing', 'landscaping', 'cleaning', 'handyman', 'pest control', 'heating', 'air conditioning'],
            'retail' => ['shop', 'store', 'boutique', 'market', 'florist', 'grocery', 'jewelry', 'clothing'],
            'professional' => ['marketing', 'agency', 'legal', 'lawyer', 'accountant', 'accounting', 'real estate', 'insurance', 'consulting', 'advertising', 'media', 'design', 'photography', 'qr code'],
        ];

        foreach ($patterns as $archetype => $keywords) {
            if ($this->matchesAny($keywords, $value)) {
                return $archetype;
            }
        }

        return 'default';
    }

    /**
     * @param  array<int, string>  $keywords
     */
    private function matchesAny(array $keywords, string $value): bool
    {
        foreach ($keywords as $keyword) {
            if (preg_match('/\b'.preg_quote($keyword, '/').'/u', $value) === 1) {
                return true;
            }
        }

        return false;
    }

    private function locality(array $authorizedProfile): string
    {
        $address = data_get($authorizedProfile, 'address');
        $value = is_array($address)
            ? (string) ($address['locality'] ?? '')
            : (string) $address;

        return trim(Str::ascii($value));
    }
}
