<?php

namespace App\Filament\Dashboard\Resources\ReviewRequestAssets;

use App\Constants\ReviewRequestAssetPrintSize;
use App\Constants\ReviewRequestAssetStatus;
use App\Constants\ReviewRequestAssetTemplateStyle;
use App\Constants\ReviewRequestAssetType;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\ReviewRequestAssets\Pages\CreateReviewRequestAsset;
use App\Filament\Dashboard\Resources\ReviewRequestAssets\Pages\EditReviewRequestAsset;
use App\Filament\Dashboard\Resources\ReviewRequestAssets\Pages\ListReviewRequestAssets;
use App\Filament\Dashboard\Support\LocationScopedDashboardResource;
use App\Models\Location;
use App\Models\ReviewRequestAsset;
use App\Services\Greplio\ReviewRequestReviewLinkResolver;
use App\Services\TenantPermissionService;
use BackedEnum;
use Barryvdh\DomPDF\Facade\Pdf;
use chillerlan\QRCode\QRCode;
use Filament\Actions\Action;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

class ReviewRequestAssetResource extends Resource
{
    protected static ?string $model = ReviewRequestAsset::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedQrCode;

    protected static ?int $navigationSort = 20;

    protected static ?string $recordTitleAttribute = 'asset_type';

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(__('Destination'))
                    ->description(__('Where customers land after scanning the QR code.'))
                    ->schema([
                        Grid::make(2)
                            ->schema([
                                Select::make('location_id')
                                    ->label(__('Location'))
                                    ->helperText(__('Choose the location. The review link will auto-populate when available.'))
                                    ->options(fn () => LocationScopedDashboardResource::locationOptions())
                                    ->default(fn (): ?int => self::locationIdFromQuery())
                                    ->required()
                                    ->searchable()
                                    ->live()
                                    ->afterStateUpdated(function (?string $state, Set $set, Get $get): void {
                                        if (blank($state)) {
                                            $set('review_link', '');
                                            $set('review_link_source_label', null);

                                            return;
                                        }

                                        if (filled($get('review_link'))) {
                                            return;
                                        }

                                        $location = Location::query()->whereKey($state)->first();

                                        if ($location === null) {
                                            return;
                                        }

                                        $resolved = app(ReviewRequestReviewLinkResolver::class)->resolveForLocation($location);

                                        if (filled($resolved['url'])) {
                                            $set('review_link', $resolved['url']);
                                            $set('review_link_source_label', $resolved['source_label'] ?? null);
                                        } else {
                                            $set('review_link', '');
                                            $set('review_link_source_label', $resolved['warning'] ?? __('No review link found for this location. Paste it manually.'));
                                        }
                                    }),
                                Select::make('status')
                                    ->label(__('Status'))
                                    ->options(ReviewRequestAssetStatus::options())
                                    ->default(ReviewRequestAssetStatus::ACTIVE)
                                    ->required(),
                                TextInput::make('review_link')
                                    ->label(__('Review Link'))
                                    ->helperText(fn (Get $get): string => $get('review_link_source_label') ?: __('Paste the public review link customers should open after scanning the QR code.'))
                                    ->placeholder(__('https://g.page/r/.../review'))
                                    ->url()
                                    ->required()
                                    ->maxLength(2048)
                                    ->columnSpanFull(),
                                Select::make('asset_type')
                                    ->label(__('Asset Type'))
                                    ->helperText(__('QR tracks scans in Greplio, then redirects customers to your review link.'))
                                    ->options(ReviewRequestAssetType::options())
                                    ->default(ReviewRequestAssetType::FRONT_DESK_SIGN)
                                    ->required(),
                                Toggle::make('is_default')
                                    ->label(__('Default Asset'))
                                    ->helperText(__('Use this as the main review link for the selected location.')),
                            ]),
                    ])
                    ->columnSpanFull(),

                Section::make(__('Design'))
                    ->description(__('Choose how the printable sign or card looks.'))
                    ->schema([
                        Grid::make(3)
                            ->schema([
                                Select::make('print_size')
                                    ->label(__('Print Size'))
                                    ->options(ReviewRequestAssetPrintSize::options())
                                    ->default('a4')
                                    ->required()
                                    ->live(),
                                Select::make('orientation')
                                    ->label(__('Orientation'))
                                    ->options(ReviewRequestAssetTemplateStyle::orientations())
                                    ->default('portrait')
                                    ->required(),
                                Select::make('template_style')
                                    ->label(__('Template Style'))
                                    ->options(ReviewRequestAssetTemplateStyle::options())
                                    ->default(ReviewRequestAssetTemplateStyle::PREMIUM_CENTERED)
                                    ->required()
                                    ->live(),
                                TextInput::make('accent_color')
                                    ->label(__('Accent Color'))
                                    ->placeholder('#0d9488')
                                    ->maxLength(7)
                                    ->helperText(__('Hex color code for accents and headline.')),
                                Toggle::make('show_google_review_text_badge')
                                    ->label(__('Show "Review us on Google" badge'))
                                    ->default(true)
                                    ->helperText(__('Text badge only. Google logo imagery requires approved brand usage.')),
                                Toggle::make('show_fallback_url')
                                    ->label(__('Show scan URL text'))
                                    ->default(true)
                                    ->helperText(__('Display the short tracking URL below the QR.')),
                            ]),
                    ])
                    ->columnSpanFull(),

                Section::make(__('Text'))
                    ->description(__('The message customers see on the printable.'))
                    ->schema([
                        Grid::make(1)
                            ->schema([
                                TextInput::make('headline')
                                    ->label(__('Headline'))
                                    ->default(__('Review us on Google'))
                                    ->maxLength(120)
                                    ->helperText(__('Main call-to-action above the QR code.')),
                                Textarea::make('custom_message')
                                    ->label(__('Message'))
                                    ->helperText(__('Ask for honest feedback. Do not ask only for 5-star reviews or offer rewards.'))
                                    ->default(ReviewRequestAsset::SAFE_DEFAULT_MESSAGE)
                                    ->rows(2)
                                    ->maxLength(500),
                            ]),
                    ])
                    ->columnSpanFull(),

                Section::make(__('Preview'))
                    ->description(__('QR tracks scans in Greplio, then redirects customers to your Google review page.'))
                    ->schema([])
                    ->columnSpanFull(),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('location.name')
                    ->label(__('Location'))
                    ->searchable()
                    ->sortable(),
                TextColumn::make('asset_type')
                    ->label(__('Asset Type'))
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => ReviewRequestAssetType::options()[$state] ?? str($state)->headline()->toString())
                    ->sortable(),
                TextColumn::make('custom_message')
                    ->label(__('Message'))
                    ->limit(80)
                    ->searchable(),
                TextColumn::make('review_link')
                    ->label(__('Review Link'))
                    ->limit(60)
                    ->searchable(),
                TextColumn::make('scan_count')
                    ->label(__('Scans'))
                    ->sortable(),
                TextColumn::make('last_scanned_at')
                    ->label(__('Last Scanned'))
                    ->dateTime(config('app.datetime_format'))
                    ->sortable()
                    ->placeholder(__('Never')),
                TextColumn::make('status')
                    ->label(__('Status'))
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => ReviewRequestAssetStatus::options()[$state] ?? str($state)->headline()->toString())
                    ->sortable(),
                IconColumn::make('is_default')
                    ->label(__('Default'))
                    ->boolean(),
                TextColumn::make('updated_at')
                    ->label(__('Updated At'))
                    ->dateTime(config('app.datetime_format'))
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('location_id')
                    ->label(__('Location'))
                    ->options(fn () => LocationScopedDashboardResource::locationOptions()),
                SelectFilter::make('asset_type')
                    ->label(__('Asset Type'))
                    ->options(ReviewRequestAssetType::options()),
                SelectFilter::make('status')
                    ->label(__('Status'))
                    ->options(ReviewRequestAssetStatus::options()),
            ])
            ->recordActions([
                Action::make('downloadPdf')
                    ->label(__('Download PDF'))
                    ->icon('heroicon-o-document-arrow-down')
                    ->action(function (ReviewRequestAsset $record) {
                        $record->loadMissing('location');
                        $payload = json_decode($record->qr_payload ?? '{}', true) ?: [];
                        $pdf = Pdf::loadView('greplio.review-request-assets.printable', [
                            'asset' => $record,
                            'qrDataUri' => $payload['svg_data_uri'] ?? (new QRCode)->render($record->scan_url ?? $record->review_link),
                        ]);
                        $meta = $record->metadata ?? [];
                        $size = $meta['print_size'] ?? 'a4';
                        $style = $meta['template_style'] ?? 'premium';
                        $filename = Str::slug($record->location->name.'-'.$record->asset_type.'-'.$size.'-'.$style).'.pdf';

                        return response()->streamDownload(
                            function () use ($pdf): void {
                                echo $pdf->output();
                            },
                            $filename,
                            ['Content-Type' => 'application/pdf'],
                        );
                    }),
                EditAction::make(),
                DeleteAction::make()
                    ->visible(fn (ReviewRequestAsset $record): bool => auth()->user()?->can('delete', $record) ?? false),
            ])
            ->bulkActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make()
                        ->modalHeading(__('Delete selected records?')),
                ]),
            ])
            ->defaultSort('updated_at', 'desc')
            ->emptyStateHeading(__('No QR review assets yet'))
            ->emptyStateDescription(__('QR assets track scans and redirect customers to your review link. Add a location first, then create a front-desk sign, card, or similar asset to download.'));
    }

    public static function getPages(): array
    {
        return [
            'index' => ListReviewRequestAssets::route('/'),
            'create' => CreateReviewRequestAsset::route('/create'),
            'edit' => EditReviewRequestAsset::route('/{record}/edit'),
        ];
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->with('location')
            ->tap(fn (Builder $query): Builder => LocationScopedDashboardResource::scope($query));
    }

    public static function canAccess(): bool
    {
        if (Filament::getTenant() === null || auth()->user() === null) {
            return false;
        }

        /** @var TenantPermissionService $tenantPermissionService */
        $tenantPermissionService = app(TenantPermissionService::class);

        return $tenantPermissionService->tenantUserHasPermissionTo(
            Filament::getTenant(),
            auth()->user(),
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
        );
    }

    public static function getNavigationGroup(): ?string
    {
        return __('Get More Reviews');
    }

    public static function getNavigationLabel(): string
    {
        return __('QR Review Assets');
    }

    public static function getPluralModelLabel(): string
    {
        return __('QR Review Assets');
    }

    public static function getModelLabel(): string
    {
        return __('QR Review Asset');
    }

    /**
     * Optional deep-link prefill for the activation flow. Only returns a
     * location id the current user can already access.
     */
    private static function locationIdFromQuery(): ?int
    {
        $locationId = request()->integer('location_id');

        if ($locationId <= 0) {
            return null;
        }

        $allowed = LocationScopedDashboardResource::locationOptions();

        return array_key_exists($locationId, $allowed) || array_key_exists((string) $locationId, $allowed)
            ? $locationId
            : null;
    }
}
