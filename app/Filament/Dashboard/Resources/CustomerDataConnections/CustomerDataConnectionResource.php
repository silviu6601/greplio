<?php

namespace App\Filament\Dashboard\Resources\CustomerDataConnections;

use App\Constants\CustomerDataConnectionStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\CustomerDataConnections\Pages\CreateCustomerDataConnection;
use App\Filament\Dashboard\Resources\CustomerDataConnections\Pages\EditCustomerDataConnection;
use App\Filament\Dashboard\Resources\CustomerDataConnections\Pages\ListCustomerDataConnections;
use App\Filament\Dashboard\Support\LocationScopedDashboardResource;
use App\Models\CustomerDataConnection;
use App\Services\TenantPermissionService;
use BackedEnum;
use Filament\Actions\Action as TableAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\View;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

class CustomerDataConnectionResource extends Resource
{
    public static function getModelLabel(): string
    {
        return __('Customer Data Source');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Customer Data Sources');
    }

    protected static ?string $model = CustomerDataConnection::class;

    /** Step 24H.3 — now surfaced inside the Integrations destination. */
    protected static bool $shouldRegisterNavigation = false;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowRightEndOnRectangle;

    protected static ?string $navigationLabel = 'Customer Data Sources';

    protected static string|UnitEnum|null $navigationGroup = 'Settings';

    protected static ?int $navigationSort = 20;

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

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('Connection'))
                ->description(__('Ingest legitimate customer/visit events from booking software, POS, practice management, or automation platforms (Zapier/Make/n8n).'))
                ->schema([
                    Grid::make(2)->schema([
                        TextInput::make('name')
                            ->label(__('Connection name'))
                            ->required()
                            ->maxLength(255),
                        Select::make('source_type')
                            ->label(__('Source type'))
                            ->options([
                                'zapier' => 'Zapier / Make / n8n',
                                'booking' => 'Booking software',
                                'practice_management' => 'Practice management',
                                'pos' => 'POS',
                                'custom' => 'Custom integration',
                            ])
                            ->default('custom')
                            ->required(),
                    ]),
                    Repeater::make('external_location_mapping')
                        ->label(__('External location mapping'))
                        ->helperText(__('Map external location keys from your source to Greplio locations. Unmapped events are stored as unresolved and never silently assigned.'))
                        ->schema([
                            Grid::make(2)->schema([
                                TextInput::make('external_key')
                                    ->label(__('External location key'))
                                    ->required()
                                    ->maxLength(255),
                                Select::make('location_id')
                                    ->label(__('Greplio location'))
                                    ->options(fn () => LocationScopedDashboardResource::locationOptions())
                                    ->required()
                                    ->searchable(),
                            ]),
                        ])
                        ->default([])
                        ->collapsible(),
                ])->columnSpanFull(),
            Section::make(__('API endpoint'))
                ->visible(fn (?CustomerDataConnection $record): bool => $record !== null)
                ->schema([
                    View::make('filament.dashboard.components.customer-data-connection-instructions')
                        ->viewData(fn (?CustomerDataConnection $record): array => [
                            'connection' => $record,
                        ]),
                ])->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->label(__('Connection'))
                    ->searchable()
                    ->sortable(),
                TextColumn::make('source_type')
                    ->label(__('Source'))
                    ->badge(),
                TextColumn::make('status')
                    ->label(__('Status'))
                    ->badge()
                    ->color(fn (string $state): string => $state === CustomerDataConnectionStatus::ACTIVE ? 'success' : 'danger'),
                TextColumn::make('last_ingestion_at')
                    ->label(__('Last ingestion'))
                    ->dateTime()
                    ->placeholder(__('Never')),
                TextColumn::make('events_accepted')
                    ->label(__('Events accepted'))
                    ->numeric(),
                TextColumn::make('recipients_created')
                    ->label(__('Recipients created'))
                    ->numeric(),
            ])
            ->filters([])
            ->actions([
                TableAction::make('revoke')
                    ->label(__('Revoke'))
                    ->icon(Heroicon::OutlinedStopCircle)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->visible(fn (CustomerDataConnection $record): bool => $record->status === CustomerDataConnectionStatus::ACTIVE)
                    ->action(function (CustomerDataConnection $record): void {
                        $record->update(['status' => CustomerDataConnectionStatus::REVOKED]);
                        Notification::make()->title(__('Credential revoked. The integration token no longer works.'))->danger()->send();
                    }),
            ])
            ->bulkActions([]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListCustomerDataConnections::route('/'),
            'create' => CreateCustomerDataConnection::route('/create'),
            'edit' => EditCustomerDataConnection::route('/{record}/edit'),
        ];
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->where('tenant_id', Filament::getTenant()?->id);
    }
}
