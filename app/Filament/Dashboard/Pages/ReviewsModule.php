<?php

namespace App\Filament\Dashboard\Pages;

use App\Filament\Dashboard\Resources\ReviewReplyDrafts\ReviewReplyDraftResource;
use App\Filament\Dashboard\Resources\ReviewReportabilityAnalyses\ReviewReportabilityAnalysisResource;
use App\Filament\Dashboard\Resources\ReviewRiskAlerts\ReviewRiskAlertResource;
use App\Filament\Dashboard\Resources\Reviews\ReviewResource;
use App\Filament\Dashboard\Support\DashboardNavigation;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Throwable;
use UnitEnum;

class ReviewsModule extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedStar;

    protected static string|UnitEnum|null $navigationGroup = null;

    protected static ?int $navigationSort = 2;

    protected static ?string $slug = 'reviews-module';

    protected string $view = 'filament.dashboard.pages.reviews-module';

    public function getTitle(): string
    {
        return __('Reviews');
    }

    public function getSubheading(): ?string
    {
        return __('Manage reviews, risks, reportable content, and AI reply drafts.');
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
        return __('Manage reviews, risks, reportable content, and AI reply drafts.');
    }

    public function moduleSections(): array
    {
        return DashboardNavigation::reviewsSections();
    }

    /**
     * @return array<int, array{label: string, description: string, url: ?string, enabled: bool}>
     */
    public function reviewCards(): array
    {
        return [
            $this->resourceLink(__('All Reviews'), __('Read, filter, and inspect imported Google reviews.'), ReviewResource::class),
            $this->resourceLink(__('Needs Reply'), __('Find reviews that need an owner response or reply draft.'), ReviewResource::class),
            $this->resourceLink(__('Risk Alerts'), __('Review urgent reputation risks before they escalate.'), ReviewRiskAlertResource::class),
            $this->resourceLink(__('AI Reply Drafts'), __('Review and copy safe, brand-aware draft replies.'), ReviewReplyDraftResource::class),
            $this->resourceLink(__('Reportable Reviews'), __('Assess reviews that may qualify for reporting.'), ReviewReportabilityAnalysisResource::class),
        ];
    }

    private function resourceLink(string $label, string $description, string $resource): array
    {
        try {
            $enabled = $resource::canAccess();
        } catch (Throwable) {
            $enabled = false;
        }

        return [
            'label' => $label,
            'description' => $description,
            'url' => $enabled ? $resource::getUrl('index') : null,
            'enabled' => $enabled,
        ];
    }
}
