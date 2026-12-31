<?php

namespace App\Services;

use App\Jobs\GenerateGrowthReportJob;
use App\Models\BusinessFact;
use App\Models\Location;
use App\Models\ProfileSnapshot;
use App\Models\ProspectReport;
use App\Models\ProspectSearch;
use App\Models\User;
use App\Services\BusinessManager\BusinessContextService;
use App\Services\ContinuousIntelligence\ContinuousIntelligenceService;
use App\Services\GrowthReport\GrowthReportStore;
use App\Services\ProfileOptimization\GoogleProfileReadService;
use App\Services\ProfileOptimization\ProfileOptimizationException;
use App\Services\Prospects\IntelligenceVersions;
use App\Services\Prospects\ProspectReportAccessService;
use App\Services\Prospects\ProspectReportService;
use App\Services\Prospects\ProspectSettingsService;
use App\Services\WeeklyManager\WeeklyManagerService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Throwable;

/**
 * The first growth analysis of a connected business. It starts from the identity Google already
 * confirmed, so the owner never searches for the business again, and it only ties the existing
 * public report pipeline to the location.
 */
class LocationAnalysisService
{
    public const FACT = 'intelligence.analysis';

    public const READY = 'ready';

    public const PREPARING = 'preparing';

    public const FAILED = 'failed';

    public const PAUSED = 'paused';

    public const NOT_STARTED = 'not_started';

    public const NEEDS_PROFILE = 'needs_profile';

    /** A build that has not moved for this long is offered again. */
    private const STALE_HOURS = 3;

    public function __construct(
        private readonly ContinuousIntelligenceService $intelligence,
        private readonly BusinessContextService $context,
        private readonly GrowthReportStore $store,
        private readonly ProspectReportService $reports,
        private readonly ProspectReportAccessService $access,
        private readonly ProspectSettingsService $settings,
        private readonly GoogleProfileReadService $profiles,
    ) {}

    public function state(Location $location): string
    {
        if ($this->intelligence->sourceReport($location) !== null) {
            return self::READY;
        }

        $report = $this->pending($location);

        if ($report !== null && ! $this->failed($report)) {
            return self::PREPARING;
        }

        if ($report !== null) {
            return $this->spendingPaused() ? self::PAUSED : self::FAILED;
        }

        if ($this->identity($location) === null) {
            return self::NEEDS_PROFILE;
        }

        return $this->spendingPaused() ? self::PAUSED : self::NOT_STARTED;
    }

    /**
     * Reuses a matching analysis when there is one, otherwise queues a new one. Safe to repeat:
     * a finished or running analysis is never bought twice.
     */
    public function start(Location $location, User $user): string
    {
        $lock = Cache::lock('location-analysis:'.$location->getKey(), 60);

        if (! $lock->get()) {
            return self::PREPARING;
        }

        try {
            if ($this->intelligence->sourceReport($location) !== null) {
                return self::READY;
            }

            $pending = $this->pending($location);

            if ($pending !== null && ! $this->failed($pending)) {
                return $this->finish($location, $pending, $user);
            }

            // A build whose presentation failed still holds the evidence already bought. The
            // intelligence engine reads that evidence directly instead of buying it again.
            if ($pending !== null && $this->store->has($pending, 'evidence.json')) {
                return $this->finish($location, $pending, $user);
            }

            // Google's own identity comes first: without it a saved report of the same name
            // could belong to another business.
            $identity = $this->identity($location) ?? $this->readIdentity($location);

            if ($identity === null) {
                return self::NEEDS_PROFILE;
            }

            $saved = $this->intelligence->linkable($location, $user)->firstWhere('place_id', $identity['place_id']);

            if ($saved !== null) {
                $this->remember($location, $user, $saved);

                return $this->finish($location, $saved, $user);
            }

            // A report that is being built, or only lost its page, is never bought a second time.
            $report = $this->running($identity['place_id'])
                ?? ($pending?->isPubliclyAvailable() ? $pending : null);
            $held = $report ?? $this->reports->reusableFor($identity);

            if ($this->spendingPaused() && ($held === null || ! $this->store->has($held, 'snapshot.json')
                || ($report === null && $this->outdatedWording($held)))) {
                return self::PAUSED;
            }

            if ($report === null) {
                // Reuses a matching analysis, rewrites outdated wording, or starts a new one.
                $report = $this->reports->queue($this->search($identity), $identity['key']);
            } elseif ($report->isPubliclyAvailable()) {
                GenerateGrowthReportJob::ensure($report);
            }

            // A retry starts its own clock.
            $report->touch();
            $this->remember($location, $user, $report);

            return $this->finish($location, $report, $user);
        } finally {
            $lock->release();
        }
    }

    /**
     * The same automatic start, without a page visit. Used by the scheduler and
     * after the Business Twin is ready; the first tenant manager stands in for
     * the owner so background processing never blocks on a signed-in session.
     */
    public function startInBackground(Location $location): string
    {
        if ($this->intelligence->sourceReport($location) !== null) {
            return self::READY;
        }

        $user = $location->tenant?->users()
            ->whereNotNull('email_verified_at')
            ->orderBy('id')
            ->get()
            ->first(fn (User $candidate): bool => $this->accessForBackground($location, $candidate));

        if ($user === null) {
            return self::NOT_STARTED;
        }

        return $this->start($location, $user);
    }

    private function accessForBackground(Location $location, User $user): bool
    {
        try {
            return app(LocationAccessService::class)->canManage($user, $location);
        } catch (Throwable) {
            return false;
        }
    }

    /** Finishes a built analysis whose completion was missed. */
    public function advance(Location $location, User $user): void
    {
        $report = $this->pending($location);

        if ($report !== null && ($this->store->has($report, 'snapshot.json') || $this->store->has($report, 'evidence.json')) && $this->intelligence->sourceReport($location) === null) {
            $this->start($location, $user);
        }
    }

    /** Called when a report page has been built: every location waiting for it is linked. */
    public function reportReady(ProspectReport $report): void
    {
        BusinessFact::query()->current()->where('key', self::FACT)->where('value->report_id', $report->getKey())->get()
            ->each(function (BusinessFact $fact): void {
                $location = Location::query()->find($fact->location_id);
                $user = User::query()->find($fact->value['user_id'] ?? null);

                // A background job only finishes; a new purchase always needs the customer.
                if ($location !== null && $user !== null && ($pending = $this->pending($location)) !== null && ! $this->failed($pending)) {
                    $this->start($location, $user);
                }
            });
    }

    private function outdatedWording(ProspectReport $report): bool
    {
        return $this->settings->aiEnabled() && app(IntelligenceVersions::class)->outdatedStages($report) !== [];
    }

    private function finish(Location $location, ProspectReport $report, User $user): string
    {
        if (! $this->store->has($report, 'snapshot.json') && ! $this->store->has($report, 'evidence.json')) {
            return self::PREPARING;
        }

        $this->access->claim($user, $report->uuid);
        $this->intelligence->link($location, $report);

        try {
            app(WeeklyManagerService::class)->run($location, 'manual');
        } catch (Throwable $exception) {
            // The report is linked; the next weekly check fills anything missing.
            report($exception);
        }

        return self::READY;
    }

    private function remember(Location $location, User $user, ProspectReport $report): void
    {
        $this->context->putFact($location, self::FACT, ['report_id' => $report->getKey(), 'user_id' => $user->getKey()],
            'intelligence', BusinessFact::VERIFIED_PROVIDER, 'prospect-report:'.$report->uuid, 'First growth analysis', now());
    }

    /** The same listing being analyzed right now, for this or any other workspace. */
    private function running(string $placeId): ?ProspectReport
    {
        return ProspectReport::query()->where('place_id', $placeId)->whereIn('status', ['queued', 'running'])->whereNull('revoked_at')
            ->where('updated_at', '>=', now()->subHours(self::STALE_HOURS))->latest('id')->first();
    }

    private function pending(Location $location): ?ProspectReport
    {
        $id = data_get(BusinessFact::query()->whereBelongsTo($location)->where('key', self::FACT)->current()->first()?->value, 'report_id');

        return $id === null ? null : ProspectReport::query()->find($id);
    }

    private function failed(ProspectReport $report): bool
    {
        if (in_array($report->status, ['failed', 'revoked', 'retention_expired'], true) || $report->revoked_at !== null
            || $this->store->state($report) === 'failed') {
            return true;
        }

        return ! $this->store->has($report, 'snapshot.json') && $report->updated_at->lt(now()->subHours(self::STALE_HOURS));
    }

    private function spendingPaused(): bool
    {
        return (bool) config('services.dataforseo.spending_paused') || $this->settings->paused();
    }

    /** @return ?array<string, mixed> */
    private function readIdentity(Location $location): ?array
    {
        if (! $location->isGoogleConnected()) {
            return null;
        }

        try {
            $this->profiles->refresh($location, force: true);
        } catch (ProfileOptimizationException $exception) {
            report($exception);

            return null;
        }

        return $this->identity($location);
    }

    /** @return ?array<string, mixed> the listing Google confirmed for this location */
    private function identity(Location $location): ?array
    {
        $snapshot = $location->profileSnapshots()->where('provider', 'bundle_social')->whereIn('status', ['completed', 'partial'])
            ->latest('captured_at')->first();
        $profile = $snapshot instanceof ProfileSnapshot ? (array) $snapshot->normalized : [];
        $placeId = (string) data_get($profile, 'metadata.placeId');

        if ($placeId === '') {
            return null;
        }

        $address = (array) data_get($profile, 'address', []);
        $city = (string) ($address['locality'] ?? '');

        return [
            'key' => 'connected-'.substr(hash('sha256', $placeId), 0, 40),
            'name' => (string) (data_get($profile, 'business_name') ?: $location->name),
            'address' => trim(implode(', ', array_filter([...(array) ($address['addressLines'] ?? []), $city, $address['postalCode'] ?? null]))),
            'category' => (string) data_get($profile, 'primary_category.displayName'),
            'place_id' => $placeId,
            'cid' => null,
            'search_context' => ['query' => null, 'city' => $city],
        ];
    }

    /** @param  array<string, mixed>  $identity */
    private function search(array $identity): ProspectSearch
    {
        return ProspectSearch::query()->create([
            'uuid' => (string) Str::uuid(),
            'query' => mb_substr($identity['name'], 0, 200),
            'city' => mb_substr($identity['search_context']['city'], 0, 120),
            'status' => 'completed',
            'candidates' => [$identity],
            'source_metadata' => ['provider' => 'bundle_social', 'operation' => 'connected_location', 'cost_usd' => 0],
            'expires_at' => now()->addHours(1),
        ]);
    }
}
