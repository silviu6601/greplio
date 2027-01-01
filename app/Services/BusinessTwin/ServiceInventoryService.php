<?php

namespace App\Services\BusinessTwin;

use App\Models\BusinessAction;
use App\Models\GrowthOpportunity;
use App\Models\GrowthOpportunityDecision;
use App\Models\Location;
use App\Models\User;
use App\Services\BusinessManager\ServiceIdentity;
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
        $services = $this->context->build($location)['services'];
        $structured = $this->structuredServices($location);

        $configured = collect(array_values((array) ($services['configured'] ?? [])))
            ->map(fn (string $name): array => $this->row($name, 'configured', 'On Google', $structured[$name] ?? null))
            ->values();

        $configuredKeys = $configured->map(fn (array $row): string => ServiceIdentity::canonical($row['name']));
        $offered = collect($this->aliases->terms($location, array_values((array) ($services['owner_confirmed'] ?? []))))
            ->reject(fn (string $name): bool => $configuredKeys->contains(ServiceIdentity::canonical($name)))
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
                $candidates[ServiceIdentity::canonical($name)] ??= [$name, $label];
            }
        }
        foreach ($this->questionedServices($location) as $key => [$name, $label]) {
            $candidates[$key] ??= [$name, $label];
        }

        $declined = array_map(ServiceIdentity::canonical(...), array_values((array) ($services['declined_terms'] ?? [])));
        $known = $configuredKeys->merge($offered->map(fn (array $row): string => ServiceIdentity::canonical($row['name'])))->unique();
        $suggested = collect();
        foreach ($candidates as $key => [$name, $label]) {
            if ($known->contains($key) || in_array($key, $declined, true)) {
                continue;
            }
            $suggested->push($this->row($name, 'candidate', $label, $structured[$name] ?? null));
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
        return $this->sections($location)['suggested']->count();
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

        $configured = collect((array) data_get($snapshot->normalized, 'service_items', []))
            ->map(fn (mixed $item): string => ServiceIdentity::canonical((string) data_get($item, 'freeFormServiceItem.label.displayName')))
            ->filter()
            ->all();
        $declined = GrowthOpportunityDecision::query()
            ->where('location_id', $location->getKey())
            ->where('tenant_id', $location->tenant_id)
            ->where('subject_type', 'service')
            ->where('decision', GrowthOpportunityDecision::NO)
            ->whereNull('superseded_at')
            ->pluck('subject_key')
            ->map(fn (string $key): string => ServiceIdentity::canonical($key))
            ->all();
        $already = collect([...$configured, ...$openOfferings, ...$declined])
            ->map(fn (string $name): string => ServiceIdentity::canonical($name))
            ->all();

        return collect((array) data_get($snapshot->normalized, 'primary_category.serviceTypes', []))
            ->map(fn (mixed $type): string => ServiceIdentity::canonical((string) data_get($type, 'displayName')))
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
        $key = ServiceIdentity::canonical($name);
        $opportunity = GrowthOpportunity::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->getKey())
            ->where('type', GrowthOpportunityEngine::TYPE_UNCONFIRMED_SERVICE)
            ->whereNull('superseded_at')
            ->get()
            ->first(fn (GrowthOpportunity $row): bool => ServiceIdentity::canonical((string) $row->offering) === $key);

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
            $opportunity->forceFill(['lifecycle_state' => 'confirmed', 'superseded_at' => null])->save();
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
    private function questionedServices(Location $location): array
    {
        return GrowthOpportunity::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->getKey())
            ->where('type', GrowthOpportunityEngine::TYPE_UNCONFIRMED_SERVICE)
            ->whereNull('superseded_at')
            ->whereNotIn('lifecycle_state', ['confirmed', 'declined', 'completed'])
            ->get()
            ->filter(fn (GrowthOpportunity $row): bool => data_get($row->evidence, 'source') !== 'category')
            ->mapWithKeys(function (GrowthOpportunity $row): array {
                $name = trim((string) $row->offering);
                if ($name === '') {
                    return [];
                }
                $source = (string) data_get($row->evidence, 'source');
                $label = match ($source) {
                    'website' => 'On your website',
                    'competitors' => 'Competitor evidence',
                    'search demand', 'new search' => 'Customer searches',
                    default => 'Related search',
                };

                return [ServiceIdentity::canonical($name) => [$name, $label]];
            })
            ->all();
    }
}
