<?php

namespace App\Filament\Dashboard\Resources\Locations\RelationManagers;

use App\Constants\TenancyPermissionConstants;
use App\Models\Location;
use App\Services\Greplio\Access\LocationAccessService;
use App\Services\TenantPermissionService;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\KeyValue;
use Filament\Forms\Components\TextInput;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

class ExternalLocationIdentitiesRelationManager extends RelationManager
{
    protected static string $relationship = 'externalLocationIdentities';

    protected static ?string $title = 'Google Profile IDs';

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(__('Google Profile ID'))
                    ->schema([
                        Grid::make(2)
                            ->schema([
                                TextInput::make('provider_slug')
                                    ->label(__('Provider'))
                                    ->required()
                                    ->maxLength(255),
                                TextInput::make('provider_location_id')
                                    ->label(__('Provider Location ID'))
                                    ->required()
                                    ->maxLength(255),
                                TextInput::make('external_id_type')
                                    ->label(__('External ID Type'))
                                    ->maxLength(255),
                                TextInput::make('external_id_value')
                                    ->label(__('External ID Value'))
                                    ->maxLength(255),
                                TextInput::make('place_id')
                                    ->label(__('Place ID'))
                                    ->maxLength(255),
                                TextInput::make('cid')
                                    ->label(__('CID'))
                                    ->helperText(__('Numeric Google CID only. Place IDs stay in the Place ID field.'))
                                    ->maxLength(255),
                                TextInput::make('feature_id')
                                    ->label(__('Feature ID'))
                                    ->maxLength(255),
                                TextInput::make('maps_url')
                                    ->label(__('Maps URL'))
                                    ->url(),
                                TextInput::make('profile_url')
                                    ->label(__('Profile URL'))
                                    ->url(),
                                DateTimePicker::make('last_verified_at')
                                    ->label(__('Last Verified At')),
                            ]),
                        KeyValue::make('metadata')
                            ->label(__('Metadata'))
                            ->keyLabel(__('Property name'))
                            ->valueLabel(__('Property value')),
                    ])
                    ->columnSpanFull(),
            ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->heading(__('Google Profile IDs'))
            ->recordTitleAttribute('provider_slug')
            ->columns([
                TextColumn::make('provider_slug')
                    ->label(__('Provider'))
                    ->searchable()
                    ->sortable(),
                TextColumn::make('provider_location_id')
                    ->label(__('Provider Location ID'))
                    ->searchable(),
                TextColumn::make('cid')
                    ->label(__('CID'))
                    ->description(__('Numeric Google CID'))
                    ->searchable()
                    ->toggleable(),
                TextColumn::make('place_id')
                    ->label(__('Place ID'))
                    ->searchable()
                    ->toggleable(),
                TextColumn::make('last_verified_at')
                    ->label(__('Last Verified At'))
                    ->dateTime(config('app.datetime_format'))
                    ->sortable(),
            ])
            ->filters([
                //
            ])
            ->headerActions([
                CreateAction::make()
                    ->mutateDataUsing(function (array $data): array {
                        $data['tenant_id'] = Filament::getTenant()->id;

                        return $data;
                    }),
            ])
            ->recordActions([
                EditAction::make(),
                DeleteAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ]);
    }

    public static function canViewForRecord(Model|Location $ownerRecord, string $pageClass): bool
    {
        /** @var TenantPermissionService $tenantPermissionService */
        $tenantPermissionService = app(TenantPermissionService::class);

        return $ownerRecord->tenant_id === Filament::getTenant()->id
            && $tenantPermissionService->tenantUserHasPermissionTo(
                Filament::getTenant(),
                auth()->user(),
                TenancyPermissionConstants::PERMISSION_MANAGE_LOCATION_IDENTITIES,
            )
            && app(LocationAccessService::class)->canAccessLocation(auth()->user(), Filament::getTenant(), $ownerRecord);
    }
}
