<?php

namespace App\Services\BusinessTwin;

use App\Models\GrowthOpportunity;
use App\Models\GrowthOpportunityDecision;
use App\Models\Location;
use App\Services\BusinessManager\ServiceIdentity;
use Illuminate\Support\Collection;

/**
 * One owner-friendly list of what the business offers, built from evidence the Business Twin
 * already holds. Confirmed, declined and candidate states share the existing service-decision
 * records, so one answer updates every screen and a declined offering never reappears.
 */
class ServiceInventoryService
{
    public function __construct(
        private readonly BusinessIntelligenceContext $context,
        private readonly ServiceAliases $aliases,
    ) {}

    /**
     * @return Collection<int, array{name: string, state: string, source: string, source_label: string}>
     */
    public function items(Location $location): Collection
    {
        $services = $this->context->build($location)['services'];
        $rows = [];

        foreach (array_values((array) ($services['configured'] ?? [])) as $name) {
            $rows[ServiceIdentity::canonical($name)] = $this->row($name, 'configured', 'On Google');
        }
        foreach ($this->aliases->terms($location, array_values((array) ($services['owner_confirmed'] ?? []))) as $name) {
            $rows[ServiceIdentity::canonical($name)] ??= $this->row($name, 'confirmed', 'You confirmed');
        }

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
        foreach ($this->questionedServices($location) as $name) {
            $candidates[ServiceIdentity::canonical($name)] ??= [$name, 'Related search'];
        }

        $declined = array_map(ServiceIdentity::canonical(...), array_values((array) ($services['declined_terms'] ?? [])));
        $configured = array_map(ServiceIdentity::canonical(...), array_values((array) ($services['configured'] ?? [])));
        foreach ($candidates as $key => [$name, $label]) {
            if (isset($rows[$key]) || in_array($key, $configured, true)) {
                continue;
            }
            $rows[$key] = in_array($key, $declined, true)
                ? $this->row($name, 'declined', 'You declined')
                : $this->row($name, 'candidate', $label);
        }

        uasort($rows, fn (array $a, array $b): int => $this->order($a['state']) <=> $this->order($b['state']));

        return collect(array_values($rows));
    }

    public function confirm(Location $location, string $name): void
    {
        $this->decide($location, $name, GrowthOpportunityDecision::YES);
    }

    public function decline(Location $location, string $name): void
    {
        $this->decide($location, $name, GrowthOpportunityDecision::NO);
    }

    public function unsure(Location $location, string $name): void
    {
        $this->decide($location, $name, GrowthOpportunityDecision::ASK_LATER);
    }

    public function add(Location $location, string $name): void
    {
        $name = ServiceIdentity::display($name);
        if (trim($name) === '') {
            return;
        }
        $this->decide($location, $name, GrowthOpportunityDecision::YES);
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

    /** @return array{name: string, state: string, source: string, source_label: string} */
    private function row(string $name, string $state, string $sourceLabel): array
    {
        return [
            'name' => ServiceIdentity::display($name),
            'state' => $state,
            'source' => ServiceIdentity::canonical($name),
            'source_label' => $sourceLabel,
        ];
    }

    private function order(string $state): int
    {
        return ['configured' => 0, 'confirmed' => 1, 'candidate' => 2, 'declined' => 3][$state] ?? 4;
    }

    /** Services the growth engine is still asking the owner to confirm. */
    private function questionedServices(Location $location): array
    {
        return GrowthOpportunity::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->getKey())
            ->where('type', 'unconfirmed_service')
            ->whereNull('superseded_at')
            ->whereNotIn('lifecycle_state', ['confirmed', 'declined', 'completed'])
            ->get()
            ->filter(fn (GrowthOpportunity $row): bool => data_get($row->evidence, 'source') !== 'category')
            ->pluck('offering')
            ->map(fn (string $offering): string => trim($offering))
            ->filter()
            ->unique()
            ->values()
            ->all();
    }
}
