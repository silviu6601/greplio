<?php

namespace App\Filament\Dashboard\Pages;

use App\Filament\Dashboard\Resources\ReviewRequestAssets\ReviewRequestAssetResource;
use App\Filament\Dashboard\Resources\ReviewRequestCampaigns\ReviewRequestCampaignResource;
use App\Filament\Dashboard\Resources\ReviewRequestRecipients\ReviewRequestRecipientResource;
use App\Filament\Dashboard\Resources\ReviewRequestSendingSettings\ReviewRequestSendingSettingResource;
use App\Filament\Dashboard\Resources\ReviewRequestTemplates\ReviewRequestTemplateResource;
use App\Filament\Dashboard\Support\DashboardNavigation;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Route;
use Throwable;
use UnitEnum;

class ReviewGrowth extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedQrCode;

    protected static string|UnitEnum|null $navigationGroup = null;

    protected static ?int $navigationSort = 3;

    protected static ?string $slug = 'review-growth';

    protected string $view = 'filament.dashboard.pages.review-growth';

    public function getTitle(): string
    {
        return __('Review Growth');
    }

    public function getSubheading(): ?string
    {
        return __('Get more honest Google reviews with QR assets, safe request templates, and compliant request workflows.');
    }

    public static function canAccess(): bool
    {
        return Filament::getTenant() !== null
            && auth()->user()?->canAccessTenant(Filament::getTenant()) === true;
    }

    public static function getNavigationLabel(): string
    {
        return __('Review Growth');
    }

    public function moduleDescription(): string
    {
        return __('Get more honest Google reviews with QR assets, safe request templates, and compliant request workflows.');
    }

    public function moduleSections(): array
    {
        return DashboardNavigation::reviewGrowthSections();
    }

    /**
     * @return array<int, array{label: string, description: string, url: ?string, enabled: bool, disabled?: bool}>
     */
    public function growthCards(): array
    {
        return [
            $this->resourceLink(__('QR Review Assets'), __('Download location-specific QR signs and review links.'), ReviewRequestAssetResource::class),
            $this->resourceLink(__('Review Requests'), __('Create and manage honest-feedback request campaigns.'), ReviewRequestCampaignResource::class),
            $this->resourceLink(__('Review Request Templates'), __('Create safe wording that asks for honest feedback only.'), ReviewRequestTemplateResource::class),
            $this->resourceLink(__('Review Request Recipients'), __('Manage imported recipients for request campaigns.'), ReviewRequestRecipientResource::class),
            $this->resourceLink(__('Sending Settings'), __('Configure compliant sender details and opt-out handling.'), ReviewRequestSendingSettingResource::class),
            [
                'label' => __('Performance'),
                'description' => __('Track scans, requests, clicks, and review growth when real data is available.'),
                'url' => null,
                'enabled' => false,
                'disabled' => true,
            ],
        ];
    }

    private function resourceLink(string $label, string $description, string $resource): array
    {
        try {
            $enabled = $resource::canAccess() && Route::has($resource::getRouteBaseName().'.index');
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
