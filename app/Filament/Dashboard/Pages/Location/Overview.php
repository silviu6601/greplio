<?php

namespace App\Filament\Dashboard\Pages\Location;

use App\Models\BusinessTwinRun;
use App\Services\BusinessTwin\BusinessIntelligenceContext;
use App\Services\BusinessTwin\BusinessRecommendations;
use App\Services\BusinessTwin\BusinessTwinService;
use App\Services\ContinuousIntelligence\ContinuousIntelligenceService;
use App\Services\ContinuousIntelligence\MeasurementState;
use App\Services\LocationAnalysisService;
use App\Services\MonthlyManager\MonthlyPerformanceReportService;
use App\Services\OwnerAttention;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class Overview extends LocationPage
{
    protected static ?string $slug = 'locations/{location}/overview';

    protected string $view = 'filament.dashboard.location.overview';

    public function getTitle(): string
    {
        return __('Home');
    }

    public function getSubheading(): ?string
    {
        return $this->location()->name;
    }

    /** @return ?array{state: string, rows: array<int, array{label: string, state: string, count: ?int}>} */
    public function progress(): ?array
    {
        return app(BusinessTwinService::class)->progress($this->location());
    }

    /** @return ?array{value: int, at: ?string} the public profile score from the linked report */
    public function score(): ?array
    {
        $report = app(ContinuousIntelligenceService::class)->sourceReport($this->location());

        return $report?->readiness_score === null ? null
            : ['value' => (int) $report->readiness_score, 'at' => $report->observed_at?->toIso8601String()];
    }

    /** @return array<int, array{title: string, why: string}> */
    public function opportunities(): array
    {
        $profile = $this->recommendations()->take(3)->map(fn (array $row): array => ['title' => $row['title'], 'why' => $row['why']])->all();

        return $profile ?: app(ContinuousIntelligenceService::class)->open($this->location())->take(3)
            ->map(fn ($row): array => ['title' => $row->title, 'why' => (string) $row->why_it_matters])->all();
    }

    public function emptyOpportunities(): string
    {
        return app(BusinessRecommendations::class)->unfinishedReview($this->location()) ?? match (true) {
            ! $this->hasOpportunityCheck() => app(LocationAnalysisService::class)->state($this->location()) === LocationAnalysisService::PREPARING
                ? __('Local search research is starting. Your profile recommendations appear here once I have reviewed the business.')
                : __('I need a first look at this business before I can recommend anything.'),
            ($this->check()['status'] ?? null) === 'partial' => __('Part of my last check did not complete, so there may be more to recommend.'),
            default => __('My last check found nothing new to recommend.'),
        };
    }

    /** One truthful research line, one clause per persisted fact, never claiming completion from discovery alone. */
    public function researchLine(): string
    {
        $check = $this->check();

        if ($check === null) {
            return app(LocationAnalysisService::class)->state($this->location()) === LocationAnalysisService::PREPARING
                ? __('Local search research is starting.')
                : __('Local search research has not started yet.');
        }

        $observation = (array) ($check['observation'] ?? []);
        $twinReady = app(BusinessTwinService::class)->intelligence($this->location())['state'] === 'completed';
        $keywords = collect((array) ($observation['discovered'] ?? []))->isNotEmpty();
        $competitors = collect((array) ($observation['competitors'] ?? []))->isNotEmpty();
        $maps = collect((array) ($observation['ranking'] ?? []))->contains(fn (array $scan): bool => MeasurementState::isMeasured($scan));
        $demand = $this->demandMeasured($check);

        $lines = array_values(array_filter([
            $twinReady ? __('Business information ready.') : __('Business information is not ready yet.'),
            $keywords ? __('Local keywords discovered.') : __('Keyword discovery has not produced searches yet.'),
            $demand ? __('Monthly search demand is available.') : __('Monthly search demand is temporarily unavailable.'),
            $competitors ? __('Local competitors discovered.') : __('No competitors discovered yet.'),
            $maps ? __('Google Maps measurements are available.') : __('Google Maps measurement has not returned usable points yet.'),
        ]));

        return implode(' ', $lines);
    }

    /** True only when at least one search volume figure was actually measured. */
    private function demandMeasured(?array $check): bool
    {
        $observation = (array) ($check['observation'] ?? []);

        return filled($observation['demand_at'] ?? null)
            || collect((array) ($observation['demand'] ?? []))->contains(fn (array $row): bool => is_numeric($row['volume'] ?? null));
    }

    /** @return Collection<int, array<string, mixed>> */
    public function recommendations(): Collection
    {
        return app(BusinessRecommendations::class)->open($this->location());
    }

    /** @return array<int, string> what was really done, each line backed by a stored record */
    public function progressLines(): array
    {
        $location = $this->location();
        $reviewsChecked = BusinessTwinRun::query()->where('location_id', $location->getKey())->whereIn('operation', ['public_reviews', 'authorized_reviews'])
            ->whereIn('status', ['completed', 'partial'])->where('google_location_id', $location->google_location_id)->exists();
        $found = $this->recommendations()->count();
        $drafts = $location->businessReviews()->where('reply_status', 'awaiting_approval')->count();
        $services = app(BusinessIntelligenceContext::class)->build($location)['services'];

        return array_values(array_filter([
            app(BusinessTwinService::class)->intelligence($location)['state'] === 'completed' ? __("I've reviewed your Google profile.") : null,
            $found > 0 ? trans_choice("I've found :count improvement.|I've found :count improvements.", $found) : null,
            $reviewsChecked ? __("I've checked your latest reviews.") : null,
            $drafts > 0 ? trans_choice("I've prepared :count reply for you to approve.|I've prepared :count replies for you to approve.", $drafts) : null,
            $services['configured'] === [] && $services['owner_confirmed'] === [] ? __('I need you to confirm your services.') : null,
        ]));
    }

    /** @return array<int, array{text: string, url: string}> only what is really waiting on the owner */
    public function waiting(): array
    {
        return app(OwnerAttention::class)->items($this->location());
    }

    /** When this business was last looked at: opportunities, weekly check or profile protection. */
    public function lastChecked(): ?string
    {
        $location = $this->location();
        $latest = collect([
            $this->check()['checked_at'] ?? null,
            $location->weeklyManagerCycles()->whereNotNull('summary->intelligence')->max('finished_at'),
            $location->profileGuardScans()->where('status', 'completed')->max('updated_at'),
        ])->filter()->map(fn ($at): Carbon => Carbon::parse($at))->max();

        return $latest?->isoFormat('LL');
    }

    public function hasOpportunityCheck(): bool
    {
        return $this->check() !== null;
    }

    /** @return array<int, string> the same figures Reports shows for this month */
    public function done(): array
    {
        $location = $this->location();
        $month = app(MonthlyPerformanceReportService::class)->report($location)['executive_summary'];
        // Drafts are preparation, not work completed on the business.
        $counts = [
            [$month['weekly_cycles'], ':count weekly check this month.|:count weekly checks this month.'],
            [$location->businessActions()->whereNotNull('verified_at')->where('execution_status', '!=', 'applied_verified_simulated')->count(), 'Completed and verified :count profile change.|Completed and verified :count profile changes.'],
        ];

        return array_values(array_map(
            fn (array $row): string => trans_choice($row[1], $row[0]),
            array_filter($counts, fn (array $row): bool => $row[0] > 0),
        ));
    }
}
