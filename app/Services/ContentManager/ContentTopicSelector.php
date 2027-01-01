<?php

namespace App\Services\ContentManager;

use App\Models\BusinessContentGeneration;
use App\Models\BusinessContentItem;
use App\Models\GrowthOpportunity;
use App\Models\Location;
use App\Services\BusinessManager\ServiceIdentity;
use App\Services\BusinessTwin\BusinessIntelligenceContext;
use App\Services\BusinessTwin\BusinessMarketResolver;
use App\Services\Prospects\GrowthOpportunityEngine;
use Illuminate\Support\Collection;

/**
 * Deterministic selection from evidence Greplio already holds. The AI only
 * writes after this class has chosen one confirmed offering and recorded why.
 */
class ContentTopicSelector
{
    private const ANGLES = [
        'Questions to ask about :service',
        'What customers may want to know about :service',
        'Planning around :service',
        'Understanding :service',
        'A practical introduction to :service',
    ];

    private const OPPORTUNITY_TYPES = [
        GrowthOpportunityEngine::TYPE_COMPETITOR_GAP,
        GrowthOpportunityEngine::TYPE_UNMEASURED_OFFERING,
        GrowthOpportunityEngine::TYPE_PROFILE_IMPROVEMENT,
        GrowthOpportunityEngine::TYPE_WEBSITE_GAP,
        GrowthOpportunityEngine::TYPE_SEASONAL,
        GrowthOpportunityEngine::TYPE_CONTENT,
    ];

    public function __construct(
        private readonly BusinessIntelligenceContext $context,
        private readonly BusinessMarketResolver $market,
    ) {}

    /**
     * @return Collection<int, array<string, mixed>>
     */
    public function candidates(Location $location): Collection
    {
        $context = $this->context->build($location);
        $owner = $this->context->ownerProjection($location, $context);
        $market = $this->market->resolve($location);
        $services = $this->confirmedServices($owner);

        if ($services === []) {
            return collect();
        }

        $opportunities = GrowthOpportunity::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->getKey())
            ->whereNull('superseded_at')
            ->whereIn('lifecycle_state', ['detected', 'confirmed', 'new'])
            ->whereIn('type', self::OPPORTUNITY_TYPES)
            ->orderByDesc('score')
            ->get();
        $history = BusinessContentItem::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->getKey())
            ->whereIn('content_type', ['gbp_post', 'educational_post'])
            ->whereNotIn('status', ['cancelled', 'superseded'])
            ->latest('id')
            ->get();
        $failedTopics = BusinessContentGeneration::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->getKey())
            ->where(fn ($query) => $query
                ->where('status', 'failed')
                ->orWhere(fn ($retrying) => $retrying
                    ->where('status', 'pending')
                    ->where('attempts', '>', 1)))
            ->whereNotNull('topic_snapshot')
            ->get()
            ->map(fn (BusinessContentGeneration $run): string => ServiceIdentity::canonical((string) data_get($run->topic_snapshot, 'topic', '')))
            ->filter()
            ->all();
        $supersededTopics = BusinessContentItem::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->getKey())
            ->whereIn('content_type', ['gbp_post', 'educational_post'])
            ->where('status', 'superseded')
            ->pluck('title')
            ->map(fn (mixed $title): string => ServiceIdentity::canonical((string) $title))
            ->filter()
            ->all();

        return collect($services)->map(function (string $service) use ($opportunities, $history, $failedTopics, $supersededTopics, $owner, $context, $market): array {
            $matching = $opportunities->filter(
                fn (GrowthOpportunity $opportunity): bool => $this->context->mentionsAny($service, [$opportunity->offering])
            );
            $primary = $matching->first();
            $cluster = (array) ($primary?->keyword_cluster ?? []);
            $volume = $this->volume($cluster);
            $serviceKey = ServiceIdentity::canonical($service);
            $related = $history->filter(
                fn (BusinessContentItem $item): bool => ServiceIdentity::canonical((string) $item->related_service) === $serviceKey
            );
            $rejectedTopics = $related->where('status', 'rejected')
                ->map(fn (BusinessContentItem $item): string => ServiceIdentity::canonical((string) $item->title))
                ->all();
            $usedTopics = [...$failedTopics, ...$supersededTopics, ...$related
                ->map(fn (BusinessContentItem $item): string => ServiceIdentity::canonical((string) $item->title))
                ->all()];
            $angle = null;
            $preferred = $history->count() % count(self::ANGLES);
            $angles = [
                ...array_slice(self::ANGLES, $preferred),
                ...array_slice(self::ANGLES, 0, $preferred),
            ];

            foreach ($angles as $candidateAngle) {
                $angle = str_replace(':service', $service, $candidateAngle);
                if (! in_array(ServiceIdentity::canonical($angle), $rejectedTopics, true)
                    && ! in_array(ServiceIdentity::canonical($angle), $usedTopics, true)) {
                    break;
                }
                $angle = null;
            }

            if ($angle === null) {
                return [];
            }

            $ownerPriority = $this->containsService($owner['objectives'], $service);
            $competitorGap = $matching->contains(fn (GrowthOpportunity $opportunity): bool => $opportunity->type === GrowthOpportunityEngine::TYPE_COMPETITOR_GAP
                && data_get($opportunity->evidence, 'competitor') !== null);
            $previous = $related->count();
            $score = ($previous === 0 ? 1000 : max(0, 200 - ($previous * 75)))
                + ($ownerPriority ? 300 : 0)
                + ($competitorGap ? 100 : 0)
                + min(250, $volume ?? 0);

            $reason = $this->reason($service, $volume, $matching->isNotEmpty());

            return [
                'opportunity_id' => $primary?->getKey(),
                'content_type' => 'gbp_post',
                'topic' => $angle,
                'purpose' => 'Help local customers make an informed decision about this confirmed service.',
                'related_service' => $service,
                'audience' => 'Local customers considering this confirmed service',
                'keyword_cluster' => $cluster,
                'demand_evidence' => $this->demandEvidence($service, $volume, $primary),
                'priority' => $ownerPriority ? 'high' : ($primary?->priority ?? 'medium'),
                'score' => $score,
                'customer_reason' => $reason,
                'coverage_count' => $previous,
                'owner_priority' => $ownerPriority,
                'competitor_gap' => $competitorGap,
                'evidence' => [
                    'source' => 'stored_growth_opportunities',
                    'opportunity_type' => $primary?->type,
                    'opportunity_id' => $primary?->getKey(),
                    'opportunity_fingerprint' => $primary?->evidence_fingerprint,
                    'ranking_evidence_available' => data_get($primary?->evidence, 'ranking') !== null,
                    'competitor_gap_confirmed_for_service' => $competitorGap,
                    'owner_priority_matched' => $ownerPriority,
                    'confirmed_service' => $service,
                    'declined_services_excluded' => $owner['declined_services'],
                    'previous_post_count' => $previous,
                    'market' => [
                        'locality' => $market['locality'],
                        'country' => $market['country'],
                        'language' => $market['language'],
                    ],
                    'category' => [
                        'canonical' => data_get($context, 'categories.canonical.primary.name'),
                        'localized' => data_get($context, 'categories.canonical.primary.localized_label'),
                    ],
                    'verified_website_url' => data_get($context, 'website.url'),
                    'confirmed_products' => (array) data_get($context, 'operations.products_owner_supplied', []),
                ],
            ];
        })->filter()->sort(function (array $left, array $right): int {
            return [$right['score'], ServiceIdentity::canonical($left['related_service']), ServiceIdentity::canonical($left['topic'])]
                <=> [$left['score'], ServiceIdentity::canonical($right['related_service']), ServiceIdentity::canonical($right['topic'])];
        })->values();
    }

    /** @return array<string, mixed>|null */
    public function select(Location $location): ?array
    {
        $candidate = $this->candidates($location)->first();

        return is_array($candidate) ? $candidate : null;
    }

    /**
     * @param  array<string, mixed>  $owner
     * @return array<int, string>
     */
    private function confirmedServices(array $owner): array
    {
        $confirmed = [
            ...(array) ($owner['configured_services'] ?? []),
            ...(array) ($owner['offered_services'] ?? []),
        ];
        $declined = (array) ($owner['declined_services'] ?? []);
        $seen = [];

        return array_values(array_filter($confirmed, function (mixed $value) use ($declined, &$seen): bool {
            if (! is_string($value) || trim($value) === '') {
                return false;
            }
            if ($this->context->mentionsAny($value, $declined)) {
                return false;
            }
            $key = ServiceIdentity::canonical($value);
            if (isset($seen[$key])) {
                return false;
            }
            $seen[$key] = true;

            return true;
        }));
    }

    /** @param array<string, mixed> $cluster */
    private function volume(array $cluster): ?int
    {
        foreach (['average_search_volume', 'search_volume', 'volume'] as $key) {
            if (is_numeric($cluster[$key] ?? null)) {
                return max(0, (int) $cluster[$key]);
            }
        }

        return null;
    }

    private function reason(string $service, ?int $volume, bool $hasStoredEvidence): string
    {
        if (($volume ?? 0) > 0 || $hasStoredEvidence) {
            return "Prepared because {$service} is one of your confirmed services and is relevant to searches in your local market.";
        }

        return "Prepared because {$service} is one of your confirmed services and the facts available are sufficient to help a customer.";
    }

    private function demandEvidence(string $service, ?int $volume, ?GrowthOpportunity $opportunity): string
    {
        $parts = ["Confirmed service: {$service}."];
        if ($volume !== null) {
            $parts[] = "Stored monthly keyword demand: {$volume}.";
        }
        if ($opportunity !== null) {
            $parts[] = "Stored opportunity: {$opportunity->title}.";
        }

        return implode(' ', $parts);
    }

    private function containsService(mixed $objectives, string $service): bool
    {
        $text = collect($objectives)->flatten()->filter(fn (mixed $value): bool => is_string($value))->implode(' ');

        return $text !== '' && $this->context->mentionsAny($text, [$service]);
    }
}
