<?php

namespace App\Services\Greplio\ProfileManager;

use App\Constants\GreplioAiTask;
use App\Models\GoogleProfileHealthPreparation;
use App\Models\Location;
use App\Services\Greplio\Ai\GreplioAiRouter;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Step 35B — prepare (never publish) grounded business-information wording.
 *
 * It reuses the existing off-render Profile Manager architecture: the same
 * verified facts builder, the same GreplioAiRouter, the same fingerprint gate.
 * Nothing is invented: services and attributes are only ever echoed back from
 * the verified profile payload, and the description wording must be grounded in
 * the facts Greplio actually read. When the context is too thin, nothing is
 * prepared and the customer is asked instead.
 */
class ProfileBusinessInformationPreparer
{
    public const PROMPT_VERSION = 'profile-business-information:v1';

    /** Minimum review themes or verified services/attributes needed to write wording. */
    public const MIN_GROUNDING_SIGNALS = 2;

    public function __construct(
        private readonly GoogleProfileFactsBuilder $facts,
        private readonly GreplioAiRouter $router,
    ) {}

    /**
     * @param  array<string, mixed>|null  $context
     */
    public function prepare(Location $location, ?array $context = null, bool $persist = true): ?GoogleProfileHealthPreparation
    {
        $context ??= $this->facts->build(
            $location,
            null,
            GoogleProfileManagerIntelligenceEngine::PROMPT_VERSION,
        );

        $facts = (array) ($context['facts'] ?? []);
        $verified = (array) ($facts['verified_profile'] ?? []);

        if (($verified['available'] ?? false) !== true) {
            return null;
        }

        $signals = $this->groundingSignals($facts);

        if ($signals['count'] < self::MIN_GROUNDING_SIGNALS) {
            return null;
        }

        $description = $this->needsDescription($verified) ? $this->draftDescription($facts, $signals) : null;
        $services = array_slice($this->verifiedNames((array) ($verified['services'] ?? [])), 0, 20);
        $attributes = array_slice($this->verifiedNames((array) ($verified['attributes'] ?? [])), 0, 20);

        if ($description === null && $services === [] && $attributes === []) {
            return null;
        }

        if (! $persist) {
            return new GoogleProfileHealthPreparation([
                'tenant_id' => $location->tenant_id,
                'location_id' => $location->id,
                'artifact_type' => GoogleProfileHealthPreparation::TYPE_BUSINESS_INFORMATION,
                'payload' => ['description' => $description, 'services' => $services, 'attributes' => $attributes],
                'source_facts' => $signals['sources'],
                'context_fingerprint' => (string) ($context['fingerprint'] ?? ''),
                'prompt_version' => self::PROMPT_VERSION,
            ]);
        }

        return GoogleProfileHealthPreparation::query()->updateOrCreate(
            [
                'tenant_id' => $location->tenant_id,
                'location_id' => $location->id,
                'artifact_type' => GoogleProfileHealthPreparation::TYPE_BUSINESS_INFORMATION,
            ],
            [
                'payload' => [
                    'description' => $description,
                    'services' => $services,
                    'attributes' => $attributes,
                ],
                'source_facts' => $signals['sources'],
                /*
                 * The grounding fingerprint covers exactly the facts the wording
                 * is built from, so a nightly re-sync with identical content
                 * never invalidates a good suggestion, while a real change
                 * (description, services, attributes, review themes, category)
                 * always does.
                 */
                'context_fingerprint' => $this->groundingFingerprint($facts),
                'prompt_version' => self::PROMPT_VERSION,
                'provider' => $description === null ? null : (string) config('services.greplio.ai_manager.provider'),
                'model' => $description === null ? null : (string) config('services.greplio.ai_manager.providers.'.config('services.greplio.ai_manager.provider').'.model'),
                'generated_at' => now(),
            ],
        );
    }

    /**
     * @param  array<string, mixed>  $facts
     */
    public function groundingFingerprint(array $facts): string
    {
        $verified = (array) ($facts['verified_profile'] ?? []);
        $business = (array) ($facts['business'] ?? []);
        $themes = [];

        foreach ((array) ($facts['positive_review_themes'] ?? []) as $theme) {
            $text = is_array($theme) ? trim((string) ($theme['what_customers_mention'] ?? '')) : trim((string) $theme);

            if ($text !== '') {
                $themes[] = mb_substr($text, 0, 160);
            }
        }

        return hash('sha256', (string) json_encode([
            'name' => (string) ($verified['business_name'] ?? ($business['name'] ?? '')),
            'category' => (string) ($verified['primary_category'] ?? ''),
            'city' => (string) ($business['city'] ?? ''),
            'description_bucket' => [
                'present' => ($verified['description'] ?? null) !== null,
                'meets_length' => ((int) ($verified['description_length'] ?? 0)) >= 40,
                'address_only' => $this->descriptionIsAddressOnly($verified),
            ],
            'services' => array_slice($this->verifiedNames((array) ($verified['services'] ?? [])), 0, 20),
            'attributes' => array_slice($this->verifiedNames((array) ($verified['attributes'] ?? [])), 0, 20),
            'review_themes' => array_slice($themes, 0, 8),
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /**
     * @param  array<string, mixed>  $verified
     */
    private function descriptionIsAddressOnly(array $verified): bool
    {
        $description = is_string($verified['description'] ?? null) ? trim((string) $verified['description']) : null;
        $address = mb_strtolower(trim((string) ($verified['address'] ?? '')));

        if ($description === null || $address === '') {
            return false;
        }

        return str_contains(mb_strtolower($description), $address);
    }

    /**
     * Only verified facts may ground the wording.
     *
     * @param  array<string, mixed>  $facts
     * @return array{count: int, sources: array<int, string>}
     */
    private function groundingSignals(array $facts): array
    {
        $verified = (array) ($facts['verified_profile'] ?? []);
        $sources = [];

        foreach ((array) ($facts['positive_review_themes'] ?? []) as $theme) {
            $text = is_array($theme) ? trim((string) ($theme['what_customers_mention'] ?? '')) : trim((string) $theme);

            if ($text !== '') {
                $sources[] = 'review: '.mb_substr($text, 0, 160);
            }
        }

        foreach ($this->verifiedNames((array) ($verified['services'] ?? [])) as $service) {
            $sources[] = 'service: '.$service;
        }

        foreach ($this->verifiedNames((array) ($verified['attributes'] ?? [])) as $attribute) {
            $sources[] = 'attribute: '.$attribute;
        }

        if (filled($verified['primary_category'] ?? null)) {
            $sources[] = 'category: '.(string) $verified['primary_category'];
        }

        $citable = array_values(array_filter($sources, fn (string $source): bool => ! str_starts_with($source, 'category: ')));

        return ['count' => count($citable), 'sources' => array_slice($sources, 0, 25)];
    }

    /**
     * @param  array<string, mixed>  $verified
     */
    private function needsDescription(array $verified): bool
    {
        $description = is_string($verified['description'] ?? null) ? trim((string) $verified['description']) : null;
        $length = (int) ($verified['description_length'] ?? 0);
        $address = mb_strtolower(trim((string) ($verified['address'] ?? '')));
        $normalized = mb_strtolower((string) $description);

        if ($description === null || $length < 40) {
            return true;
        }

        return $address !== '' && str_contains($normalized, $address);
    }

    /**
     * @param  array<string, mixed>  $facts
     * @param  array{count: int, sources: array<int, string>}  $signals
     */
    private function draftDescription(array $facts, array $signals): ?string
    {
        try {
            $response = $this->router->run(
                GreplioAiTask::GOOGLE_PROFILE_MANAGER,
                [
                    'system' => implode("\n", [
                        'You write a short Google Business Profile description for a local business.',
                        'Use only the supplied verified facts. Never invent services, amenities, credentials, equipment, prices, awards, accessibility, history or opening hours.',
                        'Plain language, no keyword lists, no promotional claims, no ranking or visibility promises.',
                        'Return JSON only.',
                    ]),
                    'prompt' => json_encode([
                        'task' => 'Prepare one customer-ready Google Business Profile description.',
                        'rules' => [
                            'Maximum 750 characters, 2-4 sentences.',
                            'Never use the words guarantee, ranking, best, number one or award-winning.',
                            'If the verified facts are too thin to describe this business, return an empty description.',
                        ],
                        'verified_context' => $facts,
                    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                ],
                [
                    'structured' => true,
                    'schema_name' => 'profile_business_information',
                    'schema' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'required' => ['description'],
                        'properties' => [
                            'description' => ['type' => 'string'],
                        ],
                    ],
                    'max_output_tokens' => 1200,
                ],
            );

            $structured = $response->structured;
            $text = is_array($structured) ? trim((string) Arr::get($structured, 'description', '')) : '';

            if ($text === '' || mb_strlen($text) > 900 || $this->containsForbiddenClaim($text)) {
                return null;
            }

            return $text;
        } catch (Throwable $exception) {
            Log::warning('greplio.profile_health.preparation_failed', [
                'location_id' => null,
                'exception_class' => $exception::class,
                'exception_message' => $exception->getMessage(),
            ]);

            return null;
        }
    }

    private function containsForbiddenClaim(string $text): bool
    {
        return (bool) preg_match('/(guarantee|rank|number one|#1|award-winning|voted best)/i', $text);
    }

    /**
     * @param  array<int, mixed>  $items
     * @return array<int, string>
     */
    private function verifiedNames(array $items): array
    {
        $names = [];

        foreach ($items as $item) {
            $name = is_string($item) ? trim($item) : trim((string) (is_array($item) ? ($item['name'] ?? $item['title'] ?? '') : ''));

            if ($name !== '') {
                $names[] = $name;
            }
        }

        return array_values(array_unique($names));
    }
}
