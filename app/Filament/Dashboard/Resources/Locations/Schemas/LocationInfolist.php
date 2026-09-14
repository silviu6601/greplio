<?php

namespace App\Filament\Dashboard\Resources\Locations\Schemas;

use App\Filament\Dashboard\Resources\Locations\LocationResource;
use App\Models\Location;
use App\Services\Greplio\Activation\LocationActivationSummaryService;
use App\Services\Greplio\BundleSocial\BundleGoogleBusinessConnectionService;
use App\Services\Greplio\LocationConnectionHealthService;
use App\Services\Greplio\Reporting\LocationScorecardService;
use App\Services\Greplio\Reporting\QrScanMetricsService;
use App\Services\Greplio\Reporting\ReviewRequestMetricsService;
use Carbon\Carbon;
use Filament\Facades\Filament;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Components\ViewEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Auth\Access\AuthorizationException;

class LocationInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(__('Activation'))
                    ->description(__('The natural first-time flow for this location.'))
                    ->schema([
                        ViewEntry::make('activation_summary')
                            ->hiddenLabel()
                            ->view(
                                'filament.dashboard.locations.location-activation-card',
                                fn (?Location $record): array => [
                                    'summary' => $record === null
                                        ? []
                                        : app(LocationActivationSummaryService::class)->forLocation($record),
                                ],
                            )
                            ->columnSpanFull(),
                    ])
                    ->columns(1)
                    ->columnSpanFull(),

                Section::make(__('Google Business setup'))
                    ->description(__('Check and complete this location’s Google Business connection.'))
                    ->schema([
                        ViewEntry::make('google_business_connection_card')
                            ->hiddenLabel()
                            ->view(
                                'filament.dashboard.locations.google-business-connection-card',
                                fn (?Location $record): array => self::googleBusinessConnectionViewData($record),
                            )
                            ->columnSpanFull(),
                    ])
                    ->columns(1)
                    ->columnSpanFull(),

                Section::make(__('Location scorecard'))
                    ->description(__('Based on current tenant data.'))
                    ->visible(fn (?Location $record): bool => self::scorecard($record) !== null)
                    ->schema([
                        TextEntry::make('scorecard_score')
                            ->label(__('Score'))
                            ->state(fn (?Location $record): string => (string) (self::scorecard($record)['score'] ?? 0))
                            ->badge(),
                        TextEntry::make('scorecard_health_label')
                            ->label(__('Health'))
                            ->state(fn (?Location $record): string => (string) (self::scorecard($record)['health_label'] ?? __('Watch')))
                            ->badge(),
                        TextEntry::make('scorecard_average_rating')
                            ->label(__('Average rating'))
                            ->state(fn (?Location $record): string => number_format((float) (self::metrics($record)['average_rating'] ?? 0), 2)),
                        TextEntry::make('scorecard_review_count')
                            ->label(__('Reviews'))
                            ->state(fn (?Location $record): string => (string) (self::metrics($record)['review_count'] ?? 0)),
                        TextEntry::make('scorecard_new_reviews_30d')
                            ->label(__('New reviews 30d'))
                            ->state(fn (?Location $record): string => (string) (self::metrics($record)['new_reviews_30d'] ?? 0)),
                        TextEntry::make('scorecard_low_rating_reviews_30d')
                            ->label(__('Low ratings 30d'))
                            ->state(fn (?Location $record): string => (string) (self::metrics($record)['low_rating_reviews_30d'] ?? 0)),
                        TextEntry::make('scorecard_unanswered_reviews')
                            ->label(__('Unanswered reviews'))
                            ->state(fn (?Location $record): string => (string) (self::metrics($record)['unanswered_reviews'] ?? 0)),
                        TextEntry::make('scorecard_risky_reviews_open')
                            ->label(__('Open risk alerts'))
                            ->state(fn (?Location $record): string => (string) (self::metrics($record)['risky_reviews_open'] ?? 0)),
                        TextEntry::make('scorecard_reply_drafts_pending_approval')
                            ->label(__('Pending reply drafts'))
                            ->state(fn (?Location $record): string => (string) (self::metrics($record)['reply_drafts_pending_approval'] ?? 0)),
                        TextEntry::make('scorecard_open_tasks')
                            ->label(__('Open tasks'))
                            ->state(fn (?Location $record): string => (string) (self::metrics($record)['open_tasks'] ?? 0)),
                        TextEntry::make('scorecard_overdue_tasks')
                            ->label(__('Overdue tasks'))
                            ->state(fn (?Location $record): string => (string) (self::metrics($record)['overdue_tasks'] ?? 0)),
                        TextEntry::make('scorecard_escalated_tasks')
                            ->label(__('Escalated tasks'))
                            ->state(fn (?Location $record): string => (string) (self::metrics($record)['escalated_tasks'] ?? 0)),
                        TextEntry::make('scorecard_notification_failures_30d')
                            ->label(__('Notification failures 30d'))
                            ->state(fn (?Location $record): string => (string) (self::metrics($record)['notification_delivery_failures_30d'] ?? 0)),
                        TextEntry::make('scorecard_profile_sync')
                            ->label(__('Google monitoring'))
                            ->state(fn (?Location $record): string => self::profileSyncText($record)),
                    ])
                    ->columns(4)
                    ->columnSpanFull(),

                Section::make(__('Review generation'))
                    ->description(__('QR scan and review request activity for this location.'))
                    ->visible(fn (?Location $record): bool => $record !== null)
                    ->schema([
                        TextEntry::make('qr_total_scans')
                            ->label(__('Total QR scans'))
                            ->state(fn (?Location $record): string => self::qrMetricsValue($record, 'qr_total_scans')),
                        TextEntry::make('qr_active_assets_count')
                            ->label(__('Active QR assets'))
                            ->state(fn (?Location $record): string => self::qrMetricsValue($record, 'qr_active_assets_count').' / '.self::qrMetricsValue($record, 'qr_total_assets_count').' '.__('total')),
                        TextEntry::make('qr_last_scanned_at')
                            ->label(__('Last QR scan'))
                            ->state(fn (?Location $record): string => self::qrLastScanText($record)),
                        TextEntry::make('review_requests_sent')
                            ->label(__('Review requests sent'))
                            ->state(fn (?Location $record): string => self::rrMetricsValue($record, 'review_requests_total_sent')),
                        TextEntry::make('review_requests_last_sent_at')
                            ->label(__('Last request sent'))
                            ->state(fn (?Location $record): string => self::rrLastSentText($record)),
                    ])
                    ->columns(3)
                    ->columnSpanFull(),
                Section::make(__('Location details'))
                    ->schema([
                        TextEntry::make('name')
                            ->label(__('Name')),
                        TextEntry::make('status')
                            ->label(__('Status'))
                            ->badge()
                            ->formatStateUsing(fn (?string $state): string => $state === null ? '-' : __(str($state)->headline()->toString())),
                        TextEntry::make('phone')
                            ->label(__('Phone'))
                            ->placeholder('-'),
                        TextEntry::make('website_url')
                            ->label(__('Website'))
                            ->placeholder('-'),
                        TextEntry::make('formatted_address')
                            ->label(__('Address'))
                            ->placeholder('-')
                            ->columnSpanFull(),
                        TextEntry::make('city')
                            ->label(__('City'))
                            ->placeholder('-'),
                        TextEntry::make('state')
                            ->label(__('State'))
                            ->placeholder('-'),
                        TextEntry::make('country')
                            ->label(__('Country'))
                            ->placeholder('-'),
                        TextEntry::make('external_identity_summary')
                            ->label(__('External identity'))
                            ->state(fn (Location $record): string => self::externalIdentitySummary($record))
                            ->placeholder('-'),
                        TextEntry::make('created_at')
                            ->label(__('Created At'))
                            ->dateTime(config('app.datetime_format')),
                        TextEntry::make('updated_at')
                            ->label(__('Updated At'))
                            ->dateTime(config('app.datetime_format')),
                    ])
                    ->columns(3)
                    ->columnSpanFull(),
            ]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function googleBusinessConnectionViewData(?Location $record): array
    {
        if ($record === null) {
            return [
                'connected' => false,
                'title' => __('Google Business setup required'),
                'body' => __('Connect this exact Business Profile through Bundle.social so Greplio can publish Google posts and review replies for this location.'),
                'ctaLabel' => __('Connect Google Business'),
                'ctaUrl' => '#',
                'chips' => [
                    'google_business' => __('Setup required'),
                    'posting' => __('Not ready'),
                    'review_replies' => __('Not ready'),
                ],
            ];
        }

        $health = app(LocationConnectionHealthService::class)->forLocation($record);
        $connected = (bool) app(BundleGoogleBusinessConnectionService::class)->forLocation($record)['connected'];

        return [
            'connected' => $connected,
            'title' => $connected ? __('Google Business connected') : __('Google Business setup required'),
            'body' => $connected
                ? __('This location is connected through Bundle.social. Greplio can use this connection for Google posts and review replies.')
                : __('Connect this exact Business Profile through Bundle.social so Greplio can publish Google posts and review replies for this location.'),
            'ctaLabel' => $connected ? __('Manage Google Business connection') : __('Connect Google Business'),
            'ctaUrl' => LocationResource::getUrl(
                'connect-google',
                ['record' => $record],
                true,
                'dashboard',
                tenant: Filament::getTenant(),
            ),
            'chips' => [
                'google_business' => $connected ? __('Connected') : __('Setup required'),
                'posting' => $health['posting_ready'] ? __('Ready') : __('Not ready'),
                'review_replies' => $health['review_reply_ready'] ? __('Ready') : __('Not ready'),
            ],
        ];
    }

    /**
     * @var array<string, array<string, mixed>|null>
     */
    private static array $scorecards = [];

    /**
     * @return array<string, mixed>|null
     */
    private static function scorecard(?Location $record): ?array
    {
        $tenant = Filament::getTenant();
        $user = auth()->user();

        if ($record === null || $tenant === null || $user === null) {
            return null;
        }

        $key = $tenant->id.':'.$user->id.':'.$record->id;

        if (array_key_exists($key, self::$scorecards)) {
            return self::$scorecards[$key];
        }

        try {
            return self::$scorecards[$key] = app(LocationScorecardService::class)->scorecardForLocation($tenant, $record, $user);
        } catch (AuthorizationException) {
            return self::$scorecards[$key] = null;
        }
    }

    /**
     * @return array<string, int|float|bool|string|null>
     */
    private static function metrics(?Location $record): array
    {
        return self::scorecard($record)['metrics'] ?? [];
    }

    private static function profileSyncText(?Location $record): string
    {
        $metrics = self::metrics($record);
        $status = $metrics['profile_sync_status'] ?? null;
        $lastSyncedAt = $metrics['profile_last_synced_at'] ?? null;

        if ($status === null && $lastSyncedAt === null) {
            return __('Not synced');
        }

        return trim(($status === null ? __('Synced') : str((string) $status)->headline()->toString()).($lastSyncedAt === null ? '' : ' - '.$lastSyncedAt));
    }

    private static function externalIdentitySummary(Location $record): string
    {
        $identity = $record->externalLocationIdentities()
            ->where('tenant_id', $record->tenant_id)
            ->latest('updated_at')
            ->first();

        if ($identity === null) {
            return __('Not connected');
        }

        return str($identity->provider_slug)->headline()->toString().' - '.$identity->external_id_type;
    }

    /**
     * @return array<string, mixed>
     */
    private static function qrMetrics(?Location $record): array
    {
        $tenant = Filament::getTenant();

        if ($record === null || $tenant === null) {
            return [
                'qr_total_scans' => 0,
                'qr_active_assets_count' => 0,
                'qr_total_assets_count' => 0,
                'qr_last_scanned_at' => null,
            ];
        }

        return app(QrScanMetricsService::class)->locationMetrics($tenant, $record);
    }

    private static function qrMetricsValue(?Location $record, string $key): string
    {
        return (string) (self::qrMetrics($record)[$key] ?? 0);
    }

    private static function qrLastScanText(?Location $record): string
    {
        $lastScan = self::qrMetrics($record)['qr_last_scanned_at'] ?? null;

        if ($lastScan === null) {
            return '-';
        }

        return Carbon::parse($lastScan)->diffForHumans();
    }

    /**
     * @return array<string, mixed>
     */
    private static function rrMetrics(?Location $record): array
    {
        $tenant = Filament::getTenant();

        if ($record === null || $tenant === null) {
            return [
                'review_requests_total_sent' => 0,
                'review_requests_last_sent_at' => null,
            ];
        }

        return app(ReviewRequestMetricsService::class)->locationMetrics($tenant, $record);
    }

    private static function rrMetricsValue(?Location $record, string $key): string
    {
        return (string) (self::rrMetrics($record)[$key] ?? 0);
    }

    private static function rrLastSentText(?Location $record): string
    {
        $lastSent = self::rrMetrics($record)['review_requests_last_sent_at'] ?? null;

        if ($lastSent === null) {
            return '-';
        }

        return Carbon::parse($lastSent)->diffForHumans();
    }
}
