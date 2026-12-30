<?php

namespace App\Filament\Dashboard\Pages\Location;

use App\Services\BusinessTwin\BusinessTwinService;
use App\Services\ContinuousIntelligence\ContinuousIntelligenceService;
use App\Services\MonthlyManager\MonthlyPerformanceReportService;
use App\Services\OwnerAttention;
use Illuminate\Support\Carbon;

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
        $checked = app(ContinuousIntelligenceService::class)->opportunities($this->location())->take(3)
            ->map(fn ($row): array => ['title' => $row->title, 'why' => $row->why_it_matters])->all();

        return $checked ?: array_map(fn (array $row): array => ['title' => (string) $row['title'], 'why' => (string) $row['why_it_matters']], array_slice($this->analysed(), 0, 3));
    }

    /** @return array<int, array<string, mixed>> suggestions from the newest completed profile analysis */
    public function analysed(): array
    {
        return array_values(array_filter(
            (array) (app(BusinessTwinService::class)->intelligence($this->location())['opportunities'] ?? []),
            fn (mixed $row): bool => is_array($row) && filled($row['title'] ?? null) && filled($row['why_it_matters'] ?? null),
        ));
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
            $location->weeklyManagerCycles()->max('finished_at'),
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
        $counts = [
            [$month['weekly_cycles'], ':count weekly check this month.|:count weekly checks this month.'],
            [$month['prepared_actions'], 'Prepared :count change this month.|Prepared :count changes this month.'],
            [$location->businessContentItems()->whereNotIn('status', ['cancelled', 'rejected'])->count(), 'Prepared :count post or draft.|Prepared :count posts and drafts.'],
            [$location->businessActions()->whereNotNull('verified_at')->where('execution_status', '!=', 'applied_verified_simulated')->count(), 'Completed and verified :count profile change.|Completed and verified :count profile changes.'],
        ];

        return array_values(array_map(
            fn (array $row): string => trans_choice($row[1], $row[0]),
            array_filter($counts, fn (array $row): bool => $row[0] > 0),
        ));
    }
}
