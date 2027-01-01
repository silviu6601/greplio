<?php

namespace App\Services\BusinessTwin;

use App\Models\BusinessAction;
use App\Models\GrowthOpportunity;
use App\Models\GrowthOpportunityDecision;
use App\Models\Location;
use App\Models\User;
use App\Services\BusinessManager\ServiceIdentity;
use App\Services\ContinuousIntelligence\ServiceConfirmationKey;
use App\Services\ProfileOptimization\GrowthActionBridge;
use App\Services\ProfileOptimization\ProfileOpportunityService;
use App\Services\ProfileOptimization\ProfileOptimizationException;
use App\Services\Prospects\GrowthOpportunityEngine;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * One owner-friendly service inventory, built from evidence the Business Twin already holds.
 * Confirmed, declined and candidate states share the existing service-decision records, and a
 * confirmation immediately attempts the supported Google profile improvement.
 */
class ServiceInventoryService
{
    public function __construct(
        private readonly BusinessIntelligenceContext $context,
        private readonly ServiceAliases $aliases,
        private readonly GrowthActionBridge $bridge,
        private readonly ServiceConfirmationKey $serviceKey,
    ) {}

    /**
     * @return array{
     *   configured: Collection<int, array<string, mixed>>,
     *   offered: Collection<int, array<string, mixed>>,
     *   suggested: Collection<int, array<string, mixed>>,
     *   prepared: Collection<int, BusinessAction>
     * }
     */
    public function sections(Location $location): array
    {
        $context = $this->context->build($location);
        $services = $context['services'];
        $structured = $this->structuredServices($location);
        $concept = fn (string $name): string => $this->serviceKey->fromContext($name, $context);

        $configured = collect(array_values((array) ($services['configured'] ?? [])))
            ->map(fn (string $name): array => $this->row($name, 'configured', 'On Google', $structured[$name] ?? null))
            ->values();

        $configuredKeys = $configured->map(fn (array $row): string => $concept($row['name']));
        $offered = collect($this->aliases->terms($location, array_values((array) ($services['owner_confirmed'] ?? []))))
            ->reject(fn (string $name): bool => $configuredKeys->contains($concept($name)))
            ->map(fn (string $name): array => $this->row($name, 'confirmed', 'You confirmed', $structured[$name] ?? null))
            ->values();

        $candidates = [];
        foreach ([
            'category_suggestions' => 'Google suggests',
            'publicly_observed' => 'Seen on your listing',
            'website_supported' => 'On your website',
            'review_mentioned_candidates' => 'Mentioned in reviews',
            'unconfirmed_candidates' => 'Related to your business',
        ] as $field => $label) {
            foreach (array_values((array) ($services[$field] ?? [])) as $name) {
                $candidates[$concept($name)] ??= ['name' => $name, 'source_label' => $label, 'alternate_names' => []];
                if ($candidates[$concept($name)]['name'] !== $name) {
                    $candidates[$concept($name)]['alternate_names'][] = $name;
                }
            }
        }
        foreach ($this->questionedServices($location, $context) as $key => [$name, $label, $alternates]) {
            $candidates[$key] ??= ['name' => $name, 'source_label' => $label, 'alternate_names' => []];
            foreach ($alternates as $alternate) {
                if ($alternate !== $candidates[$key]['name']) {
                    $candidates[$key]['alternate_names'][] = $alternate;
                }
            }
        }

        $declined = array_map($concept, array_values((array) ($services['declined_terms'] ?? [])));
        $known = $configuredKeys->merge($offered->map(fn (array $row): string => $concept($row['name'])))->unique();
        $suggested = collect();
        foreach ($candidates as $key => $candidate) {
            if ($known->contains($key) || in_array($key, $declined, true)) {
                continue;
            }
            $row = $this->row($candidate['name'], 'candidate', $candidate['source_label'], $structured[$candidate['name']] ?? null);
            $row['alternate_names'] = array_values(array_unique($candidate['alternate_names']));
            $suggested->push($row);
        }
        $suggested = $suggested->sortBy(fn (array $row): string => $row['name'])->values();

        $prepared = $location->businessActions()
            ->where('registry_key', 'update_service_list')
            ->whereIn('status', ['awaiting_approval', 'approved'])
            ->latest('id')
            ->get();

        return compact('configured', 'offered', 'suggested', 'prepared');
    }

    /** The number of service decisions still waiting on the owner. */
    public function pendingDecisions(Location $location): int
    {
        $snapshot = app(ProfileOpportunityService::class)->snapshot($location);

        if ($snapshot === null) {
            return 0;
        }

        $normalized = (array) $snapshot->normalized;
        $primary = (array) ($normalized['primary_category'] ?? []);
        $additional = array_values(array_filter(
            (array) ($normalized['secondary_categories'] ?? []),
            fn (mixed $category): bool => is_array($category),
        ));
        $context = [
            'market' => ['language' => Str::lower((string) (data_get($normalized, 'address.languageCode') ?: $location->search_language ?: 'en'))],
            'categories' => [
                'primary' => (string) ($primary['displayName'] ?? $primary['name'] ?? ''),
                'additional' => array_values(array_filter(array_map(
                    fn (array $category): string => (string) ($category['displayName'] ?? $category['name'] ?? ''),
                    $additional,
                ))),
                'canonical' => ['primary' => $primary, 'additional' => $additional],
            ],
        ];
        $concept = fn (string $name): string => $this->serviceKey->fromContext($name, $context);
        $configured = collect((array) ($normalized['service_items'] ?? []))
            ->map(fn (mixed $item): string => $concept((string) data_get($item, 'freeFormServiceItem.label.displayName')))
            ->filter()
            ->values();
        $decisions = GrowthOpportunityDecision::query()
            ->where('location_id', $location->getKey())
            ->where('tenant_id', $location->tenant_id)
            ->where('subject_type', 'service')
            ->whereNull('superseded_at')
            ->get(['subject_key', 'decision']);
        $declined = $decisions->where('decision', GrowthOpportunityDecision::NO)
            ->pluck('subject_key')->map($concept)->all();
        $known = $configured->merge(
            $decisions->where('decision', GrowthOpportunityDecision::YES)->pluck('subject_key')->map($concept),
        )->unique()->values();
        $candidates = [];

        foreach ((array) data_get($normalized, 'primary_category.serviceTypes', []) as $type) {
            $name = trim((string) data_get($type, 'displayName', ''));
            if ($name !== '') {
                $candidates[$concept($name)] ??= $name;
            }
        }

        foreach (GrowthOpportunity::query()
            ->where('location_id', $location->getKey())
            ->where('tenant_id', $location->tenant_id)
            ->where('type', GrowthOpportunityEngine::TYPE_UNCONFIRMED_SERVICE)
            ->whereNull('superseded_at')
            ->whereNotIn('lifecycle_state', ['confirmed', 'declined', 'completed'])
            ->get(['offering', 'evidence']) as $row) {
            if (data_get($row->evidence, 'source') === 'category') {
                continue;
            }
            $name = trim((string) $row->offering);
            if ($name === '') {
                continue;
            }
            $candidates[$concept($name)] ??= $name;
        }

        return collect($candidates)
            ->keys()
            ->reject(fn (string $key): bool => $known->contains($key) || in_array($key, $declined, true))
            ->count();
    }

    /**
     * Google catalogue suggestions that have no persisted growth opportunity
     * yet. Home and the header add this to the open opportunity count so a
     * catalogue suggestion is never missing from one screen and present on
     * another.
     *
     * @param  array<int, string>  $openOfferings  canonical names already counted
     */
    public function cataloguePendingCount(Location $location, array $openOfferings = []): int
    {
        $snapshot = app(ProfileOpportunityService::class)->snapshot($location);

        if ($snapshot === null) {
            return 0;
        }
        $normalized = (array) $snapshot->normalized;
        $primaryCategory = (array) ($normalized['primary_category'] ?? []);
        $additionalCategories = array_values(array_filter(array_map(
            fn (mixed $category): ?array => is_array($category) ? $category : null,
            (array) ($normalized['secondary_categories'] ?? []),
        )));
        $context = [
            'market' => ['language' => Str::lower((string) data_get($normalized, 'address.languageCode', 'en')) ?: 'en'],
            'categories' => [
                'primary' => (string) ($primaryCategory['displayName'] ?? $primaryCategory['name'] ?? ''),
                'additional' => array_values(array_filter(array_map(
                    fn (array $category): string => (string) ($category['displayName'] ?? $category['name'] ?? ''),
                    $additionalCategories,
                ))),
                'canonical' => ['primary' => $primaryCategory, 'additional' => $additionalCategories],
            ],
        ];
        $concept = fn (string $name): string => $this->serviceKey->fromContext($name, $context);

        $configured = collect((array) data_get($snapshot->normalized, 'service_items', []))
            ->map(fn (mixed $item): string => $concept((string) data_get($item, 'freeFormServiceItem.label.displayName')))
            ->filter()
            ->all();
        $declined = GrowthOpportunityDecision::query()
            ->where('location_id', $location->getKey())
            ->where('tenant_id', $location->tenant_id)
            ->where('subject_type', 'service')
            ->where('decision', GrowthOpportunityDecision::NO)
            ->whereNull('superseded_at')
            ->pluck('subject_key')
            ->map(fn (string $key): string => $concept($key))
            ->all();
        $already = collect([...$configured, ...$openOfferings, ...$declined])
            ->map(fn (string $name): string => $concept($name))
            ->all();

        return collect((array) data_get($snapshot->normalized, 'primary_category.serviceTypes', []))
            ->map(fn (mixed $type): string => $concept((string) data_get($type, 'displayName')))
            ->filter()
            ->unique()
            ->reject(fn (string $name): bool => in_array($name, $already, true))
            ->count();
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    public function items(Location $location): Collection
    {
        $sections = $this->sections($location);

        return $sections['configured']->concat($sections['offered'])->concat($sections['suggested'])->values();
    }

    public function confirm(Location $location, User $user, string $name): void
    {
        $this->decide($location, $name, GrowthOpportunityDecision::YES);
        $this->prepareImprovement($location, $user, $name);
    }

    public function decline(Location $location, string $name): void
    {
        $this->decide($location, $name, GrowthOpportunityDecision::NO);
    }

    public function unsure(Location $location, string $name): void
    {
        $this->decide($location, $name, GrowthOpportunityDecision::ASK_LATER);
    }

    public function add(Location $location, User $user, string $name): void
    {
        $name = ServiceIdentity::display($name);
        if (trim($name) === '') {
            return;
        }
        $this->confirm($location, $user, $name);
    }

    private function decide(Location $location, string $name, string $decision): void
    {
        $key = ServiceIdentity::canonical($name);
        if ($key === '') {
            return;
        }

        GrowthOpportunityDecision::query()->updateOrCreate(
            [
                'scope_key' => 'location:'.$location->getKey(),
                'business_key' => 'location:'.$location->getKey(),
                'subject_type' => 'service',
                'subject_key' => $key,
            ],
            [
                'tenant_id' => $location->tenant_id,
                'location_id' => $location->getKey(),
                'decision' => $decision,
                'decided_at' => now(),
                'follow_up_after' => $decision === GrowthOpportunityDecision::ASK_LATER ? now()->addDays(30) : null,
                'superseded_at' => null,
            ],
        );
    }

    /** Confirming a fact immediately tries to prepare the supported Google improvement. */
    private function prepareImprovement(Location $location, User $user, string $name): void
    {
        if (! $location->isGoogleConnected() || blank($location->bundle_team_id)) {
            return;
        }
        $context = $this->context->build($location);
        $key = ServiceIdentity::canonical($name);
        $conceptKey = $this->serviceKey->fromContext($name, $context);
        $candidates = GrowthOpportunity::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->getKey())
            ->where('type', GrowthOpportunityEngine::TYPE_UNCONFIRMED_SERVICE)
            ->whereNull('superseded_at')
            ->get()
            ->filter(fn (GrowthOpportunity $row): bool => data_get($row->evidence, 'source') !== 'category'
                && $this->serviceKey->fromContext((string) $row->offering, $context) === $conceptKey)
            ->values();
        $opportunity = $candidates->first();

        if ($opportunity === null) {
            $opportunity = new GrowthOpportunity([
                'uuid' => (string) Str::uuid(),
                'tenant_id' => $location->tenant_id,
                'location_id' => $location->getKey(),
                'scope_key' => 'location:'.$location->getKey(),
                'business_key' => 'location:'.$location->getKey(),
                'opportunity_key' => 'service:'.Str::slug($key),
                'type' => GrowthOpportunityEngine::TYPE_UNCONFIRMED_SERVICE,
                'offering' => ServiceIdentity::display($name),
                'title' => 'Add '.ServiceIdentity::display($name).' to your profile',
                'summary' => 'You confirmed this service. It is not yet on the Google profile.',
                'why_it_matters' => 'Customers can only match you to what your profile says you offer.',
                'evidence' => ['source' => 'service_inventory'],
                'score' => 50,
                'score_breakdown' => [],
                'keyword_cluster' => null,
                'future_action' => [],
                'success_measurement' => [],
                'priority' => 'high',
                'lifecycle_state' => 'confirmed',
                'detected_at' => now(),
                'evidence_freshness_at' => now(),
            ]);
            $opportunity->save();
        } else {
            foreach ($candidates as $candidate) {
                $candidate->forceFill(['lifecycle_state' => 'confirmed', 'superseded_at' => null])->save();
            }
        }

        try {
            $this->bridge->prepareService($location, $user, $opportunity);
        } catch (ProfileOptimizationException) {
            // The decision is kept; an unsupported or already-listed service simply has no draft.
        }
    }

    /** @return array{name: string, state: string, source: string, source_label: string, service_type_id: ?string} */
    private function row(string $name, string $state, string $sourceLabel, ?string $serviceTypeId = null): array
    {
        return [
            'name' => ServiceIdentity::display($name),
            'state' => $state,
            'source' => ServiceIdentity::canonical($name),
            'source_label' => $sourceLabel,
            'service_type_id' => $serviceTypeId,
        ];
    }

    /** @return array<string, string> canonical service name => official Google service type id */
    private function structuredServices(Location $location): array
    {
        $snapshot = $location->profileSnapshots()
            ->where('provider', 'bundle_social')
            ->where('status', '!=', 'failed')
            ->latest('captured_at')
            ->first();
        $types = (array) data_get($snapshot?->normalized, 'primary_category.serviceTypes', []);
        $map = [];
        foreach ($types as $type) {
            $display = (string) data_get($type, 'displayName', '');
            $id = (string) data_get($type, 'serviceTypeId', '');
            if ($display !== '' && $id !== '') {
                $map[ServiceIdentity::canonical($display)] = $id;
            }
        }

        return $map;
    }

    /**
     * Services the growth engine is still asking the owner to confirm, with a
     * source-specific reason instead of one generic label.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    private function questionedServices(Location $location, array $context): array
    {
        $rows = [];

        foreach (GrowthOpportunity::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->getKey())
            ->where('type', GrowthOpportunityEngine::TYPE_UNCONFIRMED_SERVICE)
            ->whereNull('superseded_at')
            ->whereNotIn('lifecycle_state', ['confirmed', 'declined', 'completed'])
            ->get()
            ->filter(fn (GrowthOpportunity $row): bool => data_get($row->evidence, 'source') !== 'category') as $row) {
            $name = trim((string) $row->offering);
            if ($name === '') {
                continue;
            }
            $source = (string) data_get($row->evidence, 'source');
            $label = match ($source) {
                'website' => 'On your website',
                'competitors' => 'Competitor evidence',
                'search demand', 'new search' => 'Customer searches',
                default => 'Related search',
            };
            $key = $this->serviceKey->fromContext($name, $context);
            if (! isset($rows[$key])) {
                $rows[$key] = [$name, $label, []];

                continue;
            }
            if ($name !== $rows[$key][0]) {
                $rows[$key][2][] = $name;
            }
        }

        return $rows;
    }
}
