<?php

namespace App\Filament\Dashboard\Pages;

use App\Filament\Dashboard\Resources\ReviewReplyDrafts\ReviewReplyDraftResource;
use App\Filament\Dashboard\Resources\ReviewReportabilityAnalyses\ReviewReportabilityAnalysisResource;
use App\Filament\Dashboard\Resources\ReviewRiskAlerts\ReviewRiskAlertResource;
use App\Filament\Dashboard\Resources\Reviews\ReviewResource;
use App\Filament\Dashboard\Support\DashboardNavigation;
use App\Filament\Dashboard\Support\LocationScopedDashboardResource;
use App\Models\Review;
use App\Services\Greplio\GreplioDashboardMetricsService;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

class ReviewsModule extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedStar;

    protected static string|UnitEnum|null $navigationGroup = null;

    protected static ?int $navigationSort = 2;

    protected static ?string $slug = 'reviews-module';

    protected string $view = 'filament.dashboard.pages.reviews-module';

    public string $period = 'monthly';

    public ?string $date_from = null;

    public ?string $date_until = null;

    public ?int $location_id = null;

    public function mount(): void
    {
        $this->date_from ??= now()->startOfMonth()->toDateString();
        $this->date_until ??= now()->endOfMonth()->toDateString();
    }

    public function getTitle(): string
    {
        return __('Reviews');
    }

    public function getSubheading(): ?string
    {
        return __('Monitor Google reviews, approve AI drafts, handle risks, and find reviews that need action.');
    }

    public static function canAccess(): bool
    {
        return Filament::getTenant() !== null
            && auth()->user()?->canAccessTenant(Filament::getTenant()) === true;
    }

    public static function getNavigationLabel(): string
    {
        return __('Reviews');
    }

    public function moduleDescription(): string
    {
        return __('Monitor Google reviews, approve AI drafts, handle risks, and find reviews that need action.');
    }

    public function moduleSections(): array
    {
        return DashboardNavigation::reviewsSections();
    }

    public function updatedPeriod(): void
    {
        if ($this->period === 'weekly') {
            $this->date_from = now()->startOfWeek()->toDateString();
            $this->date_until = now()->endOfWeek()->toDateString();
        }

        if ($this->period === 'monthly') {
            $this->date_from = now()->startOfMonth()->toDateString();
            $this->date_until = now()->endOfMonth()->toDateString();
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function reviewsData(): array
    {
        $tenant = Filament::getTenant();

        if ($tenant === null) {
            return [];
        }

        return app(GreplioDashboardMetricsService::class)->metricsForTenant(
            $tenant,
            $this->accessibleLocationIds(),
            $this->location_id,
            CarbonImmutable::parse($this->date_from)->startOfDay(),
            CarbonImmutable::parse($this->date_until)->endOfDay(),
        );
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function needsReplyRows(): array
    {
        $tenant = Filament::getTenant();
        $locationIds = $this->selectedLocationIds();

        if ($tenant === null || $locationIds === []) {
            return [];
        }

        return Review::query()
            ->with('location:id,name')
            ->withCount('replyDrafts')
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds)
            ->where('is_answered', false)
            ->latest('reviewed_at')
            ->latest('id')
            ->limit(6)
            ->get(['id', 'tenant_id', 'location_id', 'reviewer_name', 'rating', 'review_text', 'reviewed_at', 'is_answered'])
            ->map(fn (Review $review): array => [
                'location' => $review->location?->name,
                'reviewer_name' => $review->reviewer_name,
                'rating' => (int) $review->rating,
                'excerpt' => str((string) $review->review_text)->limit(120)->toString(),
                'reviewed_at' => $review->reviewed_at,
                'draft_status' => $review->reply_drafts_count > 0 ? __('Draft ready') : __('No draft yet'),
            ])
            ->all();
    }

    /**
     * @return array<int, string>
     */
    public function locationOptions(): array
    {
        return LocationScopedDashboardResource::locationOptions();
    }

    /**
     * @return array<int, array{label: string, description: string, url: ?string, enabled: bool}>
     */
    public function workspaceLinks(): array
    {
        return [
            $this->resourceLink(__('Feed'), __('Open the full review feed with location, rating, answered status, risk, sentiment, and reportability filters.'), ReviewResource::class),
            $this->resourceLink(__('Needs Reply'), __('Open Reviews and filter to unanswered reviews.'), ReviewResource::class),
            $this->resourceLink(__('AI Drafts'), __('Review and copy brand-aware reply drafts. AI replies require human review.'), ReviewReplyDraftResource::class),
            $this->resourceLink(__('Risk Alerts'), __('Review urgent reputation risks before they escalate.'), ReviewRiskAlertResource::class),
            $this->resourceLink(__('Reportable'), __('Assess reviews that may qualify for reporting.'), ReviewReportabilityAnalysisResource::class),
        ];
    }

    /**
     * @return array<int, int>
     */
    private function accessibleLocationIds(): array
    {
        return LocationScopedDashboardResource::locationIds()
            ->map(fn (int|string $id): int => (int) $id)
            ->values()
            ->all();
    }

    /**
     * @return array<int, int>
     */
    private function selectedLocationIds(): array
    {
        $ids = collect($this->accessibleLocationIds());

        if ($this->location_id !== null) {
            return $ids->contains($this->location_id) ? [$this->location_id] : [];
        }

        return $ids->all();
    }

    private function resourceLink(string $label, string $description, string $resource): array
    {
        $enabled = $resource::canAccess();

        return [
            'label' => $label,
            'description' => $description,
            'url' => $enabled ? $resource::getUrl('index') : null,
            'enabled' => $enabled,
        ];
    }
}
