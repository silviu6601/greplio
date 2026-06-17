<?php

namespace App\Filament\Dashboard\Pages;

use App\Constants\ReviewRequestAssetStatus;
use App\Constants\ReviewRequestCampaignStatus;
use App\Constants\ReviewRequestChannel;
use App\Constants\ReviewRequestRecipientSource;
use App\Constants\ReviewRequestRecipientStatus;
use App\Constants\ReviewRequestTemplateStatus;
use App\Filament\Dashboard\Resources\ReviewRequestAssets\ReviewRequestAssetResource;
use App\Filament\Dashboard\Resources\ReviewRequestCampaigns\ReviewRequestCampaignResource;
use App\Filament\Dashboard\Resources\ReviewRequestRecipients\ReviewRequestRecipientResource;
use App\Filament\Dashboard\Resources\ReviewRequestSendingSettings\ReviewRequestSendingSettingResource;
use App\Filament\Dashboard\Resources\ReviewRequestTemplates\ReviewRequestTemplateResource;
use App\Filament\Dashboard\Support\DashboardNavigation;
use App\Filament\Dashboard\Support\LocationScopedDashboardResource;
use App\Models\Review;
use App\Models\ReviewRequestCampaignRecipient;
use App\Models\ReviewRequestSendingSetting;
use App\Services\Greplio\ReviewRequestSendingReadinessService;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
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
     * @return array<int, string>
     */
    public function locationOptions(): array
    {
        return LocationScopedDashboardResource::locationOptions();
    }

    /**
     * @return array<string, mixed>
     */
    public function growthData(): array
    {
        $tenant = Filament::getTenant();

        if ($tenant === null) {
            return [];
        }

        $locationIds = $this->selectedLocationIds();
        $allAccessibleLocationIds = $this->accessibleLocationIds();
        $locationsCount = count($allAccessibleLocationIds);

        $assetLink = $this->resourceLink(ReviewRequestAssetResource::class, 'index');
        $assetCreateLink = $this->resourceLink(ReviewRequestAssetResource::class, 'create');
        $campaignLink = $this->resourceLink(ReviewRequestCampaignResource::class, 'index');
        $campaignCreateLink = $this->resourceLink(ReviewRequestCampaignResource::class, 'create');
        $templateLink = $this->resourceLink(ReviewRequestTemplateResource::class, 'index');
        $templateCreateLink = $this->resourceLink(ReviewRequestTemplateResource::class, 'create');
        $recipientLink = $this->resourceLink(ReviewRequestRecipientResource::class, 'index');
        $recipientCreateLink = $this->resourceLink(ReviewRequestRecipientResource::class, 'create');
        $sendingSettingsLink = $this->resourceLink(ReviewRequestSendingSettingResource::class, 'index');

        $assetsQuery = $this->resourceQuery(ReviewRequestAssetResource::class, $assetLink['enabled']);
        $campaignsQuery = $this->resourceQuery(ReviewRequestCampaignResource::class, $campaignLink['enabled']);
        $templatesQuery = $this->resourceQuery(ReviewRequestTemplateResource::class, $templateLink['enabled']);
        $recipientsQuery = $this->resourceQuery(ReviewRequestRecipientResource::class, $recipientLink['enabled']);

        $activeAssets = $assetsQuery === null ? 0 : (clone $assetsQuery)->where('status', ReviewRequestAssetStatus::ACTIVE)->count();
        $assetLocations = $assetsQuery === null ? 0 : (clone $assetsQuery)->whereNotNull('review_link')->distinct('location_id')->count('location_id');
        $missingLocations = max(0, $locationsCount - $assetLocations);

        $campaignCount = $campaignsQuery === null ? 0 : (clone $campaignsQuery)->count();
        $campaignStatuses = $campaignsQuery === null
            ? []
            : (clone $campaignsQuery)->selectRaw('status, count(*) as aggregate')->groupBy('status')->pluck('aggregate', 'status')->map(fn (mixed $count): int => (int) $count)->all();

        $templateCount = $templatesQuery === null ? 0 : (clone $templatesQuery)->count();
        $activeTemplateCount = $templatesQuery === null ? 0 : (clone $templatesQuery)->where('status', ReviewRequestTemplateStatus::ACTIVE)->count();
        $defaultTemplateCount = $templatesQuery === null ? 0 : (clone $templatesQuery)->where('is_default', true)->count();
        $templateChannels = $templatesQuery === null
            ? []
            : (clone $templatesQuery)->selectRaw('channel, count(*) as aggregate')->groupBy('channel')->pluck('aggregate', 'channel')->map(fn (mixed $count): int => (int) $count)->all();

        $recipientCount = $recipientsQuery === null ? 0 : (clone $recipientsQuery)->count();
        $importedRecipientCount = $recipientsQuery === null ? 0 : (clone $recipientsQuery)->whereIn('source', [ReviewRequestRecipientSource::CSV, ReviewRequestRecipientSource::IMPORT])->count();
        $optedOutRecipientCount = $recipientsQuery === null ? 0 : (clone $recipientsQuery)->whereNotNull('opted_out_at')->count();

        $sentRequests = $this->sentRequestCount($locationIds, $campaignLink['enabled']);
        $newReviews = $this->newReviewsCount($tenant->id, $locationIds);
        $sendingSettings = $this->sendingSettingsData($sendingSettingsLink['enabled']);

        return [
            'summary_cards' => [
                ['label' => __('Active QR assets'), 'value' => number_format($activeAssets), 'source' => __('QR review assets')],
                ['label' => __('Review requests'), 'value' => number_format($campaignCount), 'source' => __('review request campaigns')],
                ['label' => __('Recipients'), 'value' => number_format($recipientCount), 'source' => __('review request recipients')],
                ['label' => __('Templates'), 'value' => number_format($templateCount), 'source' => __('safe request templates')],
                ['label' => __('QR scans'), 'value' => __('Not tracked yet'), 'source' => __('QR/link tracking')],
                ['label' => __('New reviews'), 'value' => number_format($newReviews), 'source' => __('synced reviews in selected period')],
            ],
            'setup' => [
                ['label' => __('Locations with review links'), 'complete' => $assetLocations > 0, 'detail' => __(':covered of :total accessible locations', ['covered' => $assetLocations, 'total' => $locationsCount])],
                ['label' => __('QR assets created'), 'complete' => $activeAssets > 0, 'detail' => __(':count active assets', ['count' => $activeAssets])],
                ['label' => __('Templates ready'), 'complete' => $activeTemplateCount > 0, 'detail' => __(':count active templates', ['count' => $activeTemplateCount])],
                ['label' => __('Recipients imported'), 'complete' => $recipientCount > 0, 'detail' => $importedRecipientCount > 0 ? __(':count imported recipients', ['count' => $importedRecipientCount]) : __(':count recipients ready', ['count' => $recipientCount])],
                ['label' => __('Sending settings configured'), 'complete' => $sendingSettings['configured'], 'detail' => $sendingSettings['status']],
            ],
            'links' => [
                'assets' => $assetLink,
                'asset_create' => $assetCreateLink,
                'campaigns' => $campaignLink,
                'campaign_create' => $campaignCreateLink,
                'templates' => $templateLink,
                'template_create' => $templateCreateLink,
                'recipients' => $recipientLink,
                'recipient_create' => $recipientCreateLink,
                'sending_settings' => $sendingSettingsLink,
            ],
            'qr_assets' => [
                'total' => $assetsQuery === null ? 0 : (clone $assetsQuery)->count(),
                'active' => $activeAssets,
                'locations_covered' => $assetLocations,
                'missing_locations' => $missingLocations,
            ],
            'requests' => [
                'total' => $campaignCount,
                'draft' => $campaignStatuses[ReviewRequestCampaignStatus::DRAFT] ?? 0,
                'scheduled' => $campaignStatuses[ReviewRequestCampaignStatus::SCHEDULED] ?? 0,
                'sent' => $sentRequests,
            ],
            'templates' => [
                'total' => $templateCount,
                'active' => $activeTemplateCount,
                'default' => $defaultTemplateCount,
                'email' => $templateChannels[ReviewRequestChannel::EMAIL] ?? 0,
                'sms' => $templateChannels[ReviewRequestChannel::SMS] ?? 0,
            ],
            'recipients' => [
                'total' => $recipientCount,
                'imported' => $importedRecipientCount,
                'opted_out' => $optedOutRecipientCount,
            ],
            'sending_settings' => $sendingSettings,
            'performance' => [
                'requests_sent' => $sentRequests,
                'qr_scans' => null,
                'clicks' => null,
                'new_reviews' => $newReviews,
                'has_tracking' => false,
            ],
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

    /**
     * @param  class-string  $resource
     * @return array{enabled: bool, url: ?string}
     */
    private function resourceLink(string $resource, string $page): array
    {
        if (! $this->safeCanAccess($resource)) {
            return ['enabled' => false, 'url' => null];
        }

        try {
            $routeName = $resource::getRouteBaseName().'.'.$page;

            if (! Route::has($routeName)) {
                return ['enabled' => false, 'url' => null];
            }

            return ['enabled' => true, 'url' => $resource::getUrl($page)];
        } catch (Throwable) {
            return ['enabled' => false, 'url' => null];
        }
    }

    /**
     * @param  class-string  $resource
     */
    private function resourceQuery(string $resource, bool $enabled): ?Builder
    {
        if (! $enabled) {
            return null;
        }

        try {
            return $resource::getEloquentQuery();
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param  class-string  $resource
     */
    private function safeCanAccess(string $resource): bool
    {
        if (Filament::getTenant() === null || auth()->user() === null) {
            return false;
        }

        try {
            return (bool) $resource::canAccess();
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @param  array<int, int>  $locationIds
     */
    private function sentRequestCount(array $locationIds, bool $campaignsEnabled): int
    {
        if (! $campaignsEnabled || $locationIds === []) {
            return 0;
        }

        return ReviewRequestCampaignRecipient::query()
            ->where('tenant_id', Filament::getTenant()->id)
            ->whereIn('location_id', $locationIds)
            ->where('status', ReviewRequestRecipientStatus::SENT)
            ->whereNotNull('sent_at')
            ->count();
    }

    /**
     * @param  array<int, int>  $locationIds
     */
    private function newReviewsCount(int $tenantId, array $locationIds): int
    {
        if ($locationIds === []) {
            return 0;
        }

        return Review::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('location_id', $locationIds)
            ->whereBetween('reviewed_at', [
                CarbonImmutable::parse($this->date_from)->startOfDay(),
                CarbonImmutable::parse($this->date_until)->endOfDay(),
            ])
            ->count();
    }

    /**
     * @return array{configured: bool, status: string, email_ready: bool, sms_ready: bool, compliance_ready: bool, exists: bool}
     */
    private function sendingSettingsData(bool $enabled): array
    {
        if (! $enabled) {
            return [
                'configured' => false,
                'status' => __('Hidden by permissions'),
                'email_ready' => false,
                'sms_ready' => false,
                'compliance_ready' => false,
                'exists' => false,
            ];
        }

        $setting = ReviewRequestSendingSetting::query()
            ->where('tenant_id', Filament::getTenant()->id)
            ->first();

        $readiness = app(ReviewRequestSendingReadinessService::class);
        $email = $readiness->checkEmailSetting($setting);
        $sms = $readiness->checkSmsSetting($setting);
        $complianceReady = $setting?->compliance_acknowledged_at !== null;
        $configured = $complianceReady && (($email['is_ready'] ?? false) || ($sms['is_ready'] ?? false));

        return [
            'configured' => $configured,
            'status' => $configured ? __('Configured') : __('Not configured'),
            'email_ready' => (bool) ($email['is_ready'] ?? false),
            'sms_ready' => (bool) ($sms['is_ready'] ?? false),
            'compliance_ready' => $complianceReady,
            'exists' => $setting !== null,
        ];
    }
}
