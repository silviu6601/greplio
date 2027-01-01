<?php

namespace App\Services\ContinuousIntelligence;

use App\Models\BusinessAction;
use App\Models\BusinessFact;
use App\Models\GrowthOpportunity;
use App\Models\GrowthOpportunityDecision;
use App\Models\Location;
use App\Models\ProspectReport;
use App\Models\User;
use App\Services\BusinessManager\BusinessContextService;
use App\Services\BusinessTwin\BusinessIntelligenceContext;
use App\Services\GrowthReport\GrowthReportStore;
use App\Services\LocationAccessService;
use App\Services\ProfileAudit\ControlledWebsiteCollector;
use App\Services\Prospects\GrowthOpportunityEngine;
use App\Services\Prospects\ProspectReportAccessService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Recurring intelligence for one managed location. The weekly manager cycle runs it and keeps
 * its result; the Growth Opportunity Engine stays the only source of opportunities.
 */
class ContinuousIntelligenceService
{
    private const SOURCE = 'intelligence.source_report';

    private const PAUSED = 'intelligence.paused';

    public function __construct(
        private readonly BusinessContextService $context,
        private readonly GrowthReportStore $store,
        private readonly ObservationBuilder $observations,
        private readonly OpportunityCandidates $candidates,
        private readonly CollectionPlanner $planner,
        private readonly ObservationChanges $changes,
        private readonly GrowthOpportunityEngine $engine,
        private readonly LocationAccessService $access,
        private readonly SearchDiscovery $discovery,
        private readonly CompetitorProfiles $competitors,
        private readonly ContextualAdvisor $advisor,
        private readonly QaLocations $qa,
        private readonly ControlledWebsiteCollector $websites,
        private readonly ObservationMerge $merger,
        private readonly ProspectReportAccessService $reports,
        private readonly BusinessIntelligenceContext $intelligence,
        private readonly KeywordRelevanceService $relevance,
    ) {}

    /**
     * The user's own reports that describe this same business: the same Google place when the
     * profile has one, otherwise the same name. Nothing is linked without the owner choosing it.
     *
     * @return Collection<int, ProspectReport>
     */
    public function linkable(Location $location, User $user): Collection
    {
        $placeId = data_get($location->profileSnapshots()->whereNotNull('normalized->metadata->placeId')->latest('captured_at')->first()?->normalized, 'metadata.placeId');
        $name = fn (?string $value): string => Str::of((string) $value)->lower()->replaceMatches('/[^a-z0-9]+/', '')->value();

        return ProspectReport::query()->whereKey($this->reports->claimed($user)->all())->whereNull('revoked_at')->latest('observed_at')->get()
            ->filter(fn (ProspectReport $report): bool => ($placeId !== null ? $report->place_id === $placeId : $name($location->name) !== '' && $name($report->business_name) === $name($location->name))
                && ($this->store->has($report, 'snapshot.json') || $this->store->has($report, 'evidence.json')))
            ->values()->toBase();
    }

    /** Ties a location to the retained evidence of the same business. */
    public function link(Location $location, ProspectReport $report): void
    {
        if ($report->revoked_at !== null || (! $this->store->has($report, 'snapshot.json') && ! $this->store->has($report, 'evidence.json'))) {
            throw new InvalidArgumentException('No retained evidence is held for that report.');
        }
        $this->context->putFact($location, self::SOURCE, ['report_id' => $report->id, 'place_id' => $report->place_id],
            'intelligence', BusinessFact::VERIFIED_PROVIDER, 'prospect-report:'.$report->uuid, 'Retained Business Growth Report evidence', now());
    }

    public function sourceReport(Location $location): ?ProspectReport
    {
        $id = data_get($this->fact($location, self::SOURCE)?->value, 'report_id');

        return $id === null ? null : ProspectReport::query()->whereNull('revoked_at')->find($id);
    }

    public function paused(Location $location): bool
    {
        return (bool) data_get($this->fact($location, self::PAUSED)?->value, 'paused', false);
    }

    public function setPaused(Location $location, User $user, bool $paused): void
    {
        $this->authorize($location, $user);
        $this->context->putFact($location, self::PAUSED, ['paused' => $paused], 'intelligence', BusinessFact::CUSTOMER_CONFIRMED, 'user:'.$user->id, 'Owner choice', now());
    }

    /**
     * One check: reuse what is fresh, renew only what is stale and allowed, then re-prioritize.
     *
     * @param  ?array<string, mixed>  $previous  the section kept by the previous cycle
     * @param  ?array<string, mixed>  $current  this cycle's own section, when it is run again
     * @return ?array<string, mixed> null when the location has no linked evidence
     */
    public function run(Location $location, ?array $previous = null, ?array $current = null): ?array
    {
        $report = $this->sourceReport($location);
        if ($report === null) {
            return null;
        }
        $paused = $this->paused($location);
        if ($paused && ($current ?? $previous) === null) {
            return null;
        }
        $lock = Cache::lock('intelligence:'.$location->id, 300);
        if (! $lock->get()) {
            throw new RuntimeException('A check for this location is already running.');
        }

        try {
            $snapshot = $this->store->json($report, 'snapshot.json');
            $evidence = $this->store->json($report, 'evidence.json');
            $simulated = $this->qa->simulated((int) $location->id);
            $readings = [$current['observation'] ?? null, $previous['observation'] ?? null];
            if ($snapshot !== []) {
                $readings = array_map(function (?array $held) use ($simulated): ?array {
                    // A record that held test values also carries their dates: only its searches are kept.
                    return $held === null || $simulated || ! $this->competitors->holdsSimulated((array) ($held['competitors'] ?? [])) ? $held
                        : array_intersect_key($held, array_flip(['discovered', 'ai_discovery_at']));
                }, $readings);
                $readings[] = $this->observations->fromReport($snapshot, $this->store->json($report, 'evidence.json'));
            } elseif ($evidence !== []) {
                $readings[] = $this->observations->fromEvidence($report, $evidence);
            }
            // Every cycle and the report are read together; an expired report erases nothing.
            $observation = $this->merger->of($readings);
            if ($observation === null || ! isset($observation['ranking'], $observation['business'])) {
                throw new RuntimeException('The retained evidence is no longer available.');
            }

            $observation['competitors'] = $this->competitors->refresh($observation, $simulated);
            if (! $simulated && $previous !== null) {
                $previous['observation']['competitors'] = $this->competitors->genuine((array) ($previous['observation']['competitors'] ?? []));
            }
            // Read afresh each check, so a later answer or profile change replaces the earlier one.
            // The same context also feeds discovery: offered and declined work, goals, service area
            // and the searches Google already recorded for this connected business.
            $context = $this->intelligence->build($location);
            $observation['owner'] = $this->intelligence->ownerProjection($location, $context);
            $observation['context_fingerprint'] = $context['fingerprint'];
            $observation['google_terms'] = array_values((array) data_get($context, 'search_intelligence.google_search_terms', []));
            $observation['market'] = $context['market'];
            $observation['business']['canonical'] = data_get($context, 'categories.canonical', []);
            $localizedCategories = array_values(array_filter([
                data_get($context, 'categories.canonical.primary.localized_label'),
                ...array_map(fn (array $identity): ?string => $identity['localized_label'] ?? null, (array) data_get($context, 'categories.canonical.additional', [])),
            ], fn (?string $label): bool => is_string($label) && $label !== ''));
            if ($localizedCategories !== []) {
                $observation['business']['categories'] = $localizedCategories;
            }
            // Scan competitors are matched against the business's own categories. The provider
            // returns localized category labels, so both the localized labels and the canonical
            // Google identities are kept here; the earlier direct categories (from retained
            // evidence) stay too, so a successful scan never filters its own trade out.
            $observation['business']['direct_categories'] = array_values(array_unique(array_filter([
                ...(array) ($observation['business']['direct_categories'] ?? []),
                ...$localizedCategories,
                (string) data_get($context, 'categories.canonical.primary.canonical_id'),
                ...array_map(fn (array $identity): ?string => $identity['canonical_id'] ?? null, (array) data_get($context, 'categories.canonical.additional', [])),
            ], fn (mixed $category): bool => is_string($category) && $category !== '')));
            $observation = $paused ? $this->discovery->classify($observation) : $this->discovery->update($report, $observation);

            if ($this->confirmedOpen($location)) {
                $observation['business']['operating']['eligible'] = true;
            }

            $answers = GrowthOpportunityDecision::query()->where('location_id', $location->id)->where('tenant_id', $location->tenant_id)
                ->where('subject_type', 'service')->whereNull('superseded_at')->get();
            $observation['confirmed'] = $answers->where('decision', GrowthOpportunityDecision::YES)->pluck('subject_key')->values()->all();
            $observation['declined'] = $answers->where('decision', GrowthOpportunityDecision::NO)->pluck('subject_key')->values()->all();
            // Older cycles recorded only a pending label; recover it into the measurement intent.
            foreach ((array) ($previous['pending'] ?? $current['pending'] ?? []) as $label) {
                if (preg_match('/^ranking:\s*(.+)$/', (string) $label, $match) === 1 && ! isset($observation['pending_measurements'][$match[1]])) {
                    $observation['pending_measurements'][$match[1]] = ['kind' => 'ranking', 'since' => now()->toIso8601String()];
                }
            }
            // Declined work must already be excluded when relevance is reconciled, so a historical
            // baseline or confirmed row can never put it back in the active plan.
            $observation = $this->relevance->prune($observation);
            // Competitor Intelligence shows the same evidence-backed findings the opportunity
            // engine prioritizes; the screen never invents a separate gap list.
            $observation['competitor_gaps'] = $this->candidates->gaps($observation);

            $plan = $this->planner->plan($observation);
            $collected = [];
            $failures = [];
            $pending = [];

            if ($paused) {
                $plan['blocked'] = 'paused';
            }

            foreach ($plan['items'] as $item) {
                $label = $item['kind'].(isset($item['keyword']) || isset($item['name']) ? ': '.($item['keyword'] ?? $item['name']) : '');
                $free = $item['estimated_usd'] == 0;
                // A measurement already paid for and queued is collected (a free read) even while
                // new paid refresh is switched off or paused; only genuinely new spend is blocked.
                $recovering = isset($item['keyword']) && isset($observation['pending_measurements'][$item['keyword']]);
                // A simulated record buys nothing and renews competitor observations only.
                $competitor = str_starts_with($item['kind'], 'competitor_') && $item['kind'] !== 'competitor_website';
                if ($paused && ! $recovering || ! $free && ! $recovering && ($simulated ? ! $competitor : $plan['blocked'] !== null)) {
                    continue;
                }
                try {
                    if ($item['kind'] === 'competitor_website') {
                        $id = $item['place_id'];
                        $site = $this->websites->collect($observation['competitors'][$id]['website']);
                        if (($site['status'] ?? null) !== 'available') {
                            continue;
                        }
                        $observation['competitors'][$id] = $this->competitors->fromWebsite($observation['competitors'][$id], $site);
                    } else {
                        $provider = $simulated ? app(SimulatedEvidenceProvider::class) : app(EvidenceProvider::class);
                        $observation = $provider->collect($report, $item, $observation);
                    }
                    $collected[] = $label.($simulated && $competitor ? ' (simulated)' : '');
                } catch (ProviderPendingException) {
                    // Paid for and queued: not a failure, and fetched by the scheduled recovery pass.
                    $pending[] = $label;
                    if (isset($item['keyword'])) {
                        // Remember what was submitted so a later cycle collects its completed result.
                        $observation['pending_measurements'][$item['keyword']] = ['kind' => $item['kind'], 'since' => now()->toIso8601String()];
                    }
                } catch (Throwable $exception) {
                    // One failure keeps the older evidence and is retried by the next check.
                    report($exception);
                    $failures[] = $label;
                }
            }
            if ($collected !== []) {
                $observation['observed_at'] = now()->toIso8601String();
                $blocked = $plan['blocked'];
                $plan = $this->planner->plan($observation);
                $plan['blocked'] = $plan['blocked'] ?? ($paused ? $blocked : null);
            }
            // A Maps scan collected just above contributes its ratings, review counts and
            // categories to the same competitor profiles, without erasing held fields.
            $observation['competitors'] = $this->competitors->refresh($observation, $simulated);
            $observation['competitor_gaps'] = $this->candidates->gaps($observation);

            $opportunities = $this->engine->monitor($report, $this->candidates->from($observation), (int) $location->tenant_id, (int) $location->id,
                (string) config('continuous_intelligence.version'), $observation['observed_at']);
            $titles = array_column($opportunities, 'title', 'opportunity_key');
            // A competitor gap links to the same owner action the engine just persisted, by its
            // stable key; the two screens never define "actionable" differently.
            $keys = collect($opportunities)->pluck('opportunity_key', 'offering_key');
            $ids = GrowthOpportunity::query()->where('tenant_id', $location->tenant_id)->where('location_id', $location->id)
                ->whereNull('superseded_at')->whereIn('opportunity_key', array_column($opportunities, 'opportunity_key'))
                ->pluck('id', 'opportunity_key');
            foreach ($observation['competitor_gaps'] as $index => $gap) {
                $observation['competitor_gaps'][$index]['opportunity_key'] = $keys->get($gap['offering_key'] ?? null);
                $observation['competitor_gaps'][$index]['opportunity_id'] = $ids->get($observation['competitor_gaps'][$index]['opportunity_key']);
            }
            $advice = $this->advisor->advise($observation, $opportunities,
                array_values(array_filter([$current['advice'] ?? null, $previous['advice'] ?? null])), (int) $location->id);
            $this->advisor->apply($advice, (int) $location->tenant_id, (int) $location->id);

            return [
                'rules_version' => config('continuous_intelligence.version'),
                'status' => $failures === [] ? ($pending === [] ? 'completed' : 'pending') : 'partial',
                'report_id' => $report->id,
                'checked_at' => now()->toIso8601String(),
                'next_check_at' => now()->next('Monday')->setTime(8, 0)->toIso8601String(),
                'observation' => $observation,
                'opportunities' => $titles,
                'changes' => $this->changes->between($previous, $observation, $titles),
                'plan' => $plan,
                'collected' => $collected,
                'failures' => $failures,
                'pending' => $pending,
                'advice' => $advice,
                // Follows the data: a simulated value stays labeled after the test setting is removed.
                'simulated' => $this->competitors->holdsSimulated($observation['competitors']),
            ];
        } finally {
            $lock->release();
        }
    }

    /**
     * Recompute derived opportunity rows and freshness from the latest retained
     * observation using the current classification rules. No provider call, no
     * purchase and no history deletion: rows that no longer qualify are
     * superseded through the existing GrowthOpportunityEngine lifecycle.
     *
     * @return array{opportunities: int, freshness: array<string, mixed>}
     */
    public function reconcile(Location $location): array
    {
        $report = $this->sourceReport($location);
        $latest = $this->latest($location);

        if ($report === null || $latest === null) {
            throw new RuntimeException('This location has no retained intelligence to reconcile.');
        }

        $lock = Cache::lock('intelligence:'.$location->id, 300);
        if (! $lock->get()) {
            throw new RuntimeException('A check for this location is already running.');
        }

        try {
            $observation = (array) ($latest['observation'] ?? []);
            // Re-read the retained discovery rows with today's classification rules so stale
            // "confirmed" flags cannot keep a misleading opportunity alive. No provider call.
            $observation = $this->discovery->classify($observation);
            $observation = $this->relevance->prune($observation);
            $observation['competitor_gaps'] = $this->candidates->gaps($observation);
            $plan = $this->planner->plan($observation);
            $opportunities = $this->engine->monitor(
                $report,
                $this->candidates->from($observation),
                (int) $location->tenant_id,
                (int) $location->id,
                (string) config('continuous_intelligence.version'),
                $observation['observed_at'] ?? now()->toIso8601String(),
            );

            $cycle = $location->weeklyManagerCycles()
                ->whereNotNull('summary->intelligence')
                ->latest('updated_at')
                ->latest('id')
                ->first();

            if ($cycle !== null) {
                $summary = (array) $cycle->summary;
                $summary['intelligence']['observation']['competitor_gaps'] = $observation['competitor_gaps'];
                $summary['intelligence']['plan'] = $plan;
                $summary['intelligence']['opportunities'] = array_column($opportunities, 'title', 'opportunity_key');
                $cycle->summary = $summary;
                $cycle->save();
            }

            return [
                'opportunities' => count($opportunities),
                'freshness' => (array) ($plan['freshness'] ?? []),
            ];
        } finally {
            $lock->release();
        }
    }

    /** @return ?array<string, mixed> the section kept by the newest check */
    public function latest(Location $location): ?array
    {
        return $location->weeklyManagerCycles()->whereNotNull('summary->intelligence')->latest('updated_at')->latest('id')->first()?->summary['intelligence'];
    }

    /** @return Collection<int, GrowthOpportunity> active, most valuable first */
    public function opportunities(Location $location): Collection
    {
        return GrowthOpportunity::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->whereNull('superseded_at')
            ->whereNotNull('evidence->monitor')
            ->orderByDesc('score')
            ->orderBy('id')
            ->get()
            ->sortBy(fn (GrowthOpportunity $o): array => [['high' => 0, 'medium' => 1][$o->priority] ?? 2, data_get($o->evidence, 'advice.rank', 999), -$o->score, $o->id])
            ->values();
    }

    /**
     * What is still worth the owner's time: nothing answered "no", put off, finished or only watched.
     * Home, the header and the businesses list all count from here.
     *
     * @return Collection<int, GrowthOpportunity>
     */
    public function open(Location $location): Collection
    {
        $rows = $this->opportunities($location)->reject(fn (GrowthOpportunity $o): bool => in_array($o->lifecycle_state, ['declined', 'rejected'], true));
        $statuses = $this->statuses($location, $rows);

        return $rows->reject(fn (GrowthOpportunity $o): bool => in_array($statuses[$o->id]['state'], ['closed', 'deferred', 'declined', 'declined_change', 'verified', 'simulated', 'watching'], true))->values();
    }

    /** The owner answers whether a service is offered, or whether the business is operating. */
    public function answer(Location $location, User $user, int $opportunityId, string $decision): void
    {
        $opportunity = $this->owned($location, $user, $opportunityId);
        $operating = $this->asksIfOpen($opportunity);
        abort_unless($operating || $opportunity->type === GrowthOpportunityEngine::TYPE_UNCONFIRMED_SERVICE, 422);
        $report = $this->sourceReport($location) ?? abort(422);
        $this->engine->recordDecision($report, $operating ? 'operating' : 'service', $operating ? 'status' : (string) $opportunity->offering,
            match ($decision) {
                'yes' => GrowthOpportunityDecision::YES,
                'no' => GrowthOpportunityDecision::NO,
                default => GrowthOpportunityDecision::ASK_LATER,
            }, tenantId: (int) $location->tenant_id, locationId: (int) $location->id);
    }

    public function asksIfOpen(GrowthOpportunity $opportunity): bool
    {
        return $opportunity->type === GrowthOpportunityEngine::TYPE_INCONSISTENCY;
    }

    private function confirmedOpen(Location $location): bool
    {
        return GrowthOpportunityDecision::query()->where('location_id', $location->id)->where('tenant_id', $location->tenant_id)
            ->where('subject_type', 'operating')->where('decision', GrowthOpportunityDecision::YES)->whereNull('superseded_at')->exists();
    }

    /** Approval of the exact prepared wording. Nothing is published by approving it. */
    public function decide(Location $location, User $user, int $opportunityId, bool $approve): void
    {
        $opportunity = $this->owned($location, $user, $opportunityId);
        $work = $this->prepared($location, $opportunity) ?? abort(422);
        GrowthOpportunityDecision::query()->updateOrCreate(
            ['scope_key' => 'location:'.$location->id, 'business_key' => $opportunity->business_key, 'subject_type' => 'prepared_work', 'subject_key' => $opportunity->opportunity_key],
            ['tenant_id' => $location->tenant_id, 'location_id' => $location->id, 'decision' => $approve ? GrowthOpportunityDecision::YES : GrowthOpportunityDecision::NO,
                'note' => hash('sha256', $work['text']), 'decided_at' => now(), 'superseded_at' => null],
        );
    }

    /** @return ?array{title: string, text: string} */
    public function prepared(Location $location, GrowthOpportunity $opportunity): ?array
    {
        if ($opportunity->type === GrowthOpportunityEngine::TYPE_UNCONFIRMED_SERVICE) {
            if ($opportunity->lifecycle_state !== 'confirmed') {
                return null;
            }
            $city = (string) data_get($opportunity->evidence, 'city');
            $in = $city === '' ? '' : ' in '.$city;
            $service = mb_strtolower((string) $opportunity->offering);

            if (data_get($opportunity->evidence, 'source') === 'category') {
                return ['title' => 'Category to add', 'text' => (string) $opportunity->offering];
            }

            // A search phrase is quoted as one; only a service name reads as something offered.
            return ['title' => 'Service description: '.$opportunity->offering,
                'text' => data_get($opportunity->evidence, 'source') === 'website'
                    ? "{$location->name} offers {$service}{$in}. Contact us and tell us what you need."
                    : "Looking for \u{201C}{$service}\u{201D}{$in}? Contact {$location->name} and tell us what you need."];
        }
        $work = data_get($opportunity->future_action, 'prepared');

        return filled($work['text'] ?? null) ? ['title' => (string) $work['title'], 'text' => (string) $work['text']] : null;
    }

    /**
     * Proposed, approved, applied and verified stay separate states.
     *
     * @return array{state: string, label: string, follow_up: ?string}
     */
    public function status(Location $location, GrowthOpportunity $opportunity): array
    {
        return $this->statuses($location, collect([$opportunity]))->first();
    }

    /**
     * The same states for many opportunities, reading changes and decisions once.
     *
     * @param  Collection<int, GrowthOpportunity>  $opportunities
     * @return Collection<int, array{state: string, label: string, follow_up: ?string}> keyed by opportunity id
     */
    public function statuses(Location $location, Collection $opportunities): Collection
    {
        if ($opportunities->isEmpty()) {
            return collect();
        }
        $actions = $location->businessActions()->whereIn('growth_opportunity_id', $opportunities->pluck('id')->all())
            ->orderBy('id')->get()->keyBy('growth_opportunity_id');
        $decisions = GrowthOpportunityDecision::query()->where('location_id', $location->id)->where('tenant_id', $location->tenant_id)
            ->where('subject_type', 'prepared_work')->whereNull('superseded_at')->get()->keyBy('subject_key');

        return $opportunities->mapWithKeys(fn (GrowthOpportunity $opportunity): array => [
            $opportunity->id => $this->state($location, $opportunity, $actions->get($opportunity->id), $decisions->get($opportunity->opportunity_key)),
        ]);
    }

    /** @return array{state: string, label: string, follow_up: ?string} */
    private function state(Location $location, GrowthOpportunity $opportunity, ?BusinessAction $action, ?GrowthOpportunityDecision $decision): array
    {
        $make = fn (string $state, string $label, ?string $followUp = null): array => ['state' => $state, 'label' => $label, 'follow_up' => $followUp];
        if ($action !== null) {
            return match (true) {
                $action->execution_status === 'applied_verified' => $make('verified', 'Verified on Google'),
                $action->execution_status === 'applied_verified_simulated' => $make('simulated', 'Verified in a test only (not on Google)'),
                $action->execution_status === 'submitted_awaiting_google_review' => $make('submitted', 'Executed: sent to Google, not yet verified'),
                $action->status === 'awaiting_approval' => $make('proposed', 'Prepared and awaiting approval (in your approvals)'),
                $action->status === 'approved' => $make('proposed', 'Approved, not yet on Google'),
                $action->status === 'applying' => $make('applying', 'Approved, being sent to Google'),
                $action->status === 'needs_confirmation' => $make('review', 'Requires confirmation (in your approvals)'),
                $action->status === 'declined' => $make('declined_change', 'You declined the profile change'),
                $action->status === 'failed' => $make('failed', 'The profile change did not go through'),
                default => $make('preparing', 'Being prepared'),
            };
        }
        if ($this->asksIfOpen($opportunity) && $opportunity->lifecycle_state === 'declined') {
            return $make('closed', 'You told me the business is not operating');
        }
        if ($opportunity->lifecycle_state === 'deferred') {
            return $make('deferred', 'I will ask you again later');
        }
        if ($this->asksIfOpen($opportunity) || $opportunity->type === GrowthOpportunityEngine::TYPE_UNCONFIRMED_SERVICE && $opportunity->lifecycle_state !== 'confirmed') {
            return $make('needs_confirmation', 'Requires confirmation');
        }
        $work = $this->prepared($location, $opportunity);
        if ($work === null) {
            return match (true) {
                $opportunity->type === GrowthOpportunityEngine::TYPE_STRONG_PERFORMER => $make('watching', 'Watching'),
                filled(data_get($opportunity->evidence, 'ask_first')) => $make('confirm_first', 'Requires confirmation'),
                default => $make('suggested', 'Suggested'),
            };
        }
        // An approval belongs to the wording it was given for.
        if ($decision === null || $decision->note !== hash('sha256', $work['text'])) {
            return $make('prepared', 'Prepared and awaiting approval');
        }

        return $decision->decision === GrowthOpportunityDecision::YES
            ? $make('approved', 'Approved by you, not yet on Google', $decision->decided_at->copy()->addDays((int) config('continuous_intelligence.freshness_days.ranking'))->toDateString())
            : $make('declined', 'You declined this wording');
    }

    private function fact(Location $location, string $key): ?BusinessFact
    {
        return BusinessFact::query()->whereBelongsTo($location)->where('tenant_id', $location->tenant_id)->where('key', $key)->current()->first();
    }

    private function owned(Location $location, User $user, int $opportunityId): GrowthOpportunity
    {
        $this->authorize($location, $user);

        return $this->opportunities($location)->firstWhere('id', $opportunityId) ?? abort(404);
    }

    private function authorize(Location $location, User $user): void
    {
        if (! $this->access->canManage($user, $location)) {
            throw new AuthorizationException;
        }
    }
}
