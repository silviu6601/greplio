<?php

namespace App\Filament\Dashboard\Resources\ReputationSourceLocations;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\ReputationSourceLocations\Pages\CreateReputationSourceLocation;
use App\Filament\Dashboard\Resources\ReputationSourceLocations\Pages\EditReputationSourceLocation;
use App\Filament\Dashboard\Resources\ReputationSourceLocations\Pages\ListReputationSourceLocations;
use App\Filament\Dashboard\Support\LocationScopedDashboardResource;
use App\Models\ReputationSourceLocation;
use App\Services\TenantPermissionService;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

/**
 * Step 14A — external review source ↔ location mapping.
 *
 * Read/intelligence-first: mapping a source never enables provider writes.
 * Matching states: matched / needs_confirmation / not_configured / invalid /
 * error.
 */
class ReputationSourceLocationResource extends Resource
{
    public static function getModelLabel(): string
    {
        return __('Review Source');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Review Sources');
    }

    protected static ?string $model = ReputationSourceLocation::class;

    /** Step 24H.3 — now surfaced inside the Integrations destination. */
    protected static bool $shouldRegisterNavigation = false;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedGlobeAlt;

    protected static ?string $navigationLabel = 'Review Sources';

    protected static string|UnitEnum|null $navigationGroup = 'Settings';

    protected static ?int $navigationSort = 30;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('Source mapping'))
                ->description(__('Map an external review source to a Greplio location. Read-only sources remain read-only.'))
                ->schema([
                    Grid::make(2)->schema([
                        Select::make('location_id')
                            ->label(__('Location'))
                            ->options(fn () => LocationScopedDashboardResource::locationOptions())
                            ->required()
                            ->searchable(),
                        Select::make('source')
                            ->label(__('Source'))
                            ->options([
                                'google' => __('Google'),
                                'yelp' => __('Yelp'),
                                'fake' => __('Demo'),
                            ])
                            ->default('yelp')
                            ->required(),
                        TextInput::make('external_location_id')
                            ->label(__('External location ID'))
                            ->required()
                            ->maxLength(255),
                        TextInput::make('external_url')
                            ->label(__('Source URL'))
                            ->url()
                            ->nullable()
                            ->maxLength(500),
                        Select::make('status')
                            ->label(__('Matching state'))
                            ->options([
                                'matched' => __('Matched'),
                                'needs_confirmation' => __('Needs confirmation'),
                                'not_configured' => __('Not configured'),
                                'invalid' => __('Invalid'),
                                'error' => __('Error'),
                            ])
                            ->default('matched'),
                    ]),
                ])->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('location.name')
                    ->label(__('Location'))
                    ->sortable(),
                TextColumn::make('source')
                    ->label(__('Source'))
                    ->badge(),
                TextColumn::make('external_location_id')
                    ->label(__('External ID'))
                    ->searchable(),
                TextColumn::make('status')
                    ->label(__('State'))
                    ->badge()
                    ->color(fn (string $state): string => $state === 'matched' ? 'success' : ($state === 'error' ? 'danger' : 'warning')),
                TextColumn::make('last_success_at')
                    ->label(__('Last sync'))
                    ->dateTime()
                    ->placeholder(__('Never')),
            ])
            ->filters([]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListReputationSourceLocations::route('/'),
            'create' => CreateReputationSourceLocation::route('/create'),
            'edit' => EditReputationSourceLocation::route('/{record}/edit'),
        ];
    }

    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery()->where('tenant_id', Filament::getTenant()?->id);

        return LocationScopedDashboardResource::scope($query);
    }

    public static function canAccess(): bool
    {
        $tenant = Filament::getTenant();

        if ($tenant === null || auth()->user() === null) {
            return false;
        }

        return app(TenantPermissionService::class)->tenantUserHasPermissionTo(
            $tenant,
            auth()->user(),
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_REQUEST_SETTINGS,
        );
    }
}
