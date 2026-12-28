<?php

namespace App\Filament\Dashboard\Pages\Location;

use App\Filament\Dashboard\Pages\ContentManager;
use App\Filament\Dashboard\Pages\ProfileOptimization;
use App\Filament\Dashboard\Pages\ReviewCenter;
use App\Services\ContinuousIntelligence\ContinuousIntelligenceService;
use App\Services\ProfileOptimization\ProfileQuestionService;
use Illuminate\Support\Carbon;

class Overview extends LocationPage
{
    protected static ?string $slug = 'locations/{location}/overview';

    protected string $view = 'filament.dashboard.location.overview';

    public function getTitle(): string
    {
        return __('Overview');
    }

    public function getSubheading(): ?string
    {
        return $this->location()->name;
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
        return app(ContinuousIntelligenceService::class)->opportunities($this->location())->take(3)
            ->map(fn ($row): array => ['title' => $row->title, 'why' => $row->why_it_matters])->all();
    }

    /** @return array<int, array{text: string, url: string}> only what is really waiting on the owner */
    public function waiting(): array
    {
        $location = $this->location();
        $id = ['location' => $location->id];
        $service = app(ContinuousIntelligenceService::class);
        $asks = $service->opportunities($location)
            ->filter(fn ($row): bool => in_array($service->status($location, $row)['state'], ['needs_confirmation', 'prepared'], true))->count();
        $items = [
            [$asks, __('recommendations need your answer'), GrowthOpportunities::getUrl($id)],
            [$location->businessActions()->where('status', 'awaiting_approval')->count(), __('profile changes need your approval'), ProfileOptimization::getUrl($id)],
            [app(ProfileQuestionService::class)->questions($location)->count(), __('short questions about your business'), ProfileOptimization::getUrl($id)],
            [$location->businessContentItems()->where('status', 'awaiting_approval')->count(), __('posts need your approval'), ContentManager::getUrl($id)],
            [$location->businessReviews()->where('reply_status', 'unanswered')->count(), __('reviews have no reply'), ReviewCenter::getUrl($id)],
        ];

        return array_values(array_map(fn (array $item): array => ['text' => $item[0].' '.$item[1], 'url' => $item[2]],
            array_filter($items, fn (array $item): bool => $item[0] > 0)));
    }

    /** @return array<int, string> */
    public function done(): array
    {
        $location = $this->location();
        $lines = [];
        if ($checked = $this->check()['checked_at'] ?? null) {
            $lines[] = __('Last checked your opportunities on :date.', ['date' => Carbon::parse($checked)->isoFormat('LL')]);
        }
        if ($drafts = $location->businessContentItems()->count()) {
            $lines[] = __('Prepared :count posts and drafts.', ['count' => $drafts]);
        }
        if ($verified = $location->businessActions()->whereNotNull('verified_at')->where('execution_status', '!=', 'applied_verified_simulated')->count()) {
            $lines[] = __('Completed and verified :count profile changes.', ['count' => $verified]);
        }

        return $lines;
    }
}
