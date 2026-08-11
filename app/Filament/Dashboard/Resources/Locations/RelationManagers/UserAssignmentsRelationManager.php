<?php

namespace App\Filament\Dashboard\Resources\Locations\RelationManagers;

use App\Constants\TenancyPermissionConstants;
use App\Models\Location;
use App\Models\LocationUserAssignment;
use App\Services\Greplio\Access\LocationAccessService;
use App\Services\TenantPermissionService;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Select;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class UserAssignmentsRelationManager extends RelationManager
{
    protected static string $relationship = 'userAssignments';

    protected static ?string $title = 'Assigned Staff';

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Grid::make(2)
                    ->schema([
                        Select::make('user_id')
                            ->label(__('Team Member'))
                            ->options(fn (): array => Filament::getTenant()
                                ->users()
                                ->orderBy('name')
                                ->pluck('name', 'users.id')
                                ->toArray())
                            ->searchable()
                            ->preload()
                            ->required(),
                        Select::make('assignment_role')
                            ->label(__('Location Role'))
                            ->options(self::roleOptions())
                            ->nullable(),
                        Checkbox::make('receives_alerts')
                            ->label(__('Receives alerts'))
                            ->default(true),
                        Checkbox::make('receives_tasks')
                            ->label(__('Receives tasks'))
                            ->default(true),
                        Checkbox::make('receives_reports')
                            ->label(__('Receives reports')),
                        Checkbox::make('is_primary')
                            ->label(__('Primary contact')),
                    ]),
            ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->heading(__('Assigned Staff'))
            ->description(__('Choose which staff members can access this location. Assigned staff will only see tasks and notifications for locations they are assigned to.'))
            ->recordTitle(fn (LocationUserAssignment $record): string => $record->user?->name ?? __('Team Member'))
            ->columns([
                TextColumn::make('user.name')
                    ->label(__('Team Member'))
                    ->searchable()
                    ->sortable(),
                TextColumn::make('assignment_role')
                    ->label(__('Location Role'))
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => $state ? Str::of($state)->replace('_', ' ')->title()->toString() : __('Assigned')),
                IconColumn::make('receives_alerts')
                    ->label(__('Alerts'))
                    ->boolean(),
                IconColumn::make('receives_tasks')
                    ->label(__('Tasks'))
                    ->boolean(),
                IconColumn::make('receives_reports')
                    ->label(__('Reports'))
                    ->boolean(),
                IconColumn::make('is_primary')
                    ->label(__('Primary'))
                    ->boolean(),
            ])
            ->headerActions([
                CreateAction::make()
                    ->label(__('Assign Team Member'))
                    ->mutateDataUsing(fn (array $data): array => $this->assignmentData($data)),
            ])
            ->recordActions([
                EditAction::make()
                    ->mutateDataUsing(fn (array $data): array => $this->assignmentData($data)),
                DeleteAction::make()
                    ->label(__('Remove Assignment')),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make()
                        ->label(__('Remove Assignments')),
                ]),
            ]);
    }

    public static function canViewForRecord(Model|Location $ownerRecord, string $pageClass): bool
    {
        return self::canManageAssignments($ownerRecord);
    }

    private function assignmentData(array $data): array
    {
        $data['tenant_id'] = Filament::getTenant()->id;
        $data['location_id'] = $this->ownerRecord->id;
        $data['created_by_user_id'] ??= auth()->id();

        return $data;
    }

    private static function canManageAssignments(Location $location): bool
    {
        /** @var TenantPermissionService $tenantPermissionService */
        $tenantPermissionService = app(TenantPermissionService::class);

        return $location->tenant_id === Filament::getTenant()?->id
            && auth()->user() !== null
            && $tenantPermissionService->tenantUserHasPermissionTo(
                Filament::getTenant(),
                auth()->user(),
                TenancyPermissionConstants::PERMISSION_MANAGE_LOCATION_ASSIGNMENTS,
            )
            && app(LocationAccessService::class)->canAccessLocation(auth()->user(), Filament::getTenant(), $location);
    }

    private static function roleOptions(): array
    {
        return collect(LocationUserAssignment::ASSIGNMENT_ROLES)
            ->mapWithKeys(fn (string $role): array => [$role => Str::of($role)->replace('_', ' ')->title()->toString()])
            ->toArray();
    }
}
