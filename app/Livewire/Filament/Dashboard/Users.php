<?php

namespace App\Livewire\Filament\Dashboard;

use App\Constants\TenancyPermissionConstants;
use App\Models\LocationUserAssignment;
use App\Models\User;
use App\Services\Greplio\Access\LocationAccessService;
use App\Services\TeamService;
use App\Services\TenantPermissionService;
use App\Services\TenantService;
use Filament\Actions\Action;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Facades\Filament;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Select;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\SelectColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Livewire\Component;

class Users extends Component implements HasActions, HasForms, HasTable
{
    use InteractsWithActions;
    use InteractsWithForms;
    use InteractsWithTable;

    public function table(Table $table): Table
    {
        return $table
            ->query(function (): Builder {
                $tenant = Filament::getTenant();

                return User::query()
                    ->whereHas('tenants', function (Builder $query) use ($tenant) {
                        $query->where('tenant_id', $tenant->id);
                    });
            })
            ->columns([
                TextColumn::make('name')
                    ->searchable(),
                TextColumn::make('email')
                    ->searchable(),
                SelectColumn::make('role')
                    ->getStateUsing(function (User $user, TenantPermissionService $tenantPermissionService) {
                        return $tenantPermissionService->getTenantUserRoles(Filament::getTenant(), $user)[0] ?? null;
                    })
                    ->options(function (TenantPermissionService $tenantPermissionService) {
                        return $tenantPermissionService->getAllAvailableTenantRolesForDisplay(Filament::getTenant());
                    })
                    ->disabled(function (User $user) {
                        return $user->id === auth()->user()->id;
                    })
                    ->updateStateUsing(function (User $user, ?string $state, TenantPermissionService $tenantPermissionService) {
                        if ($state === null) {
                            $tenantPermissionService->removeAllTenantUserRoles(Filament::getTenant(), $user);

                            return;
                        }

                        $tenantPermissionService->assignTenantUserRole(Filament::getTenant(), $user, $state);

                        Notification::make()
                            ->title(__('User role has been updated.'))
                            ->success()
                            ->send();
                    })
                    ->searchable(),
                TextColumn::make('teams')
                    ->getStateUsing(function (User $record, TeamService $teamService) {
                        $teams = $teamService->getUserTeams($record, Filament::getTenant())->pluck('name')->toArray();

                        return implode("\n", $teams);
                    })
                    ->separator("\n")
                    ->visible(fn (): bool => config('app.teams_enabled', false))
                    ->badge()
                    ->label(__('Team(s)')),
                TextColumn::make('assignedLocations')
                    ->label(__('Assigned Locations'))
                    ->getStateUsing(function (User $record): string {
                        $tenant = Filament::getTenant();
                        if ($tenant === null) {
                            return '—';
                        }

                        $locationAccess = app(LocationAccessService::class);

                        if ($locationAccess->canViewAllLocations($record, $tenant)) {
                            return __('All locations');
                        }

                        $count = $record->assignedLocations()
                            ->where('location_user_assignments.tenant_id', $tenant->id)
                            ->count();

                        return $count === 0
                            ? __('No assigned locations')
                            : trans_choice(':count location|:count locations', $count);
                    }),
                TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('updated_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                //
            ])
            ->recordActions([
                Action::make('manageLocationAccess')
                    ->label(__('Manage Location Access'))
                    ->icon('heroicon-o-map-pin')
                    ->visible(fn (User $user): bool => $this->canManageLocationAssignments($user))
                    ->modalHeading(fn (User $user): string => __('Location Access — :name', ['name' => $user->name]))
                    ->modalDescription(__('Assigned staff only see tasks and receive notifications for these locations. Working hours are managed in Staff Schedules.'))
                    ->form(fn (User $user): array => [
                        Select::make('location_ids')
                            ->label(__('Assigned Locations'))
                            ->options(fn (): array => Filament::getTenant()
                                ->locations()
                                ->orderBy('name')
                                ->pluck('name', 'id')
                                ->toArray())
                            ->multiple()
                            ->searchable()
                            ->preload()
                            ->default(fn (): array => $user->assignedLocations()
                                ->where('location_user_assignments.tenant_id', Filament::getTenant()?->id)
                                ->pluck('locations.id')
                                ->toArray()),
                        Select::make('assignment_role')
                            ->label(__('Assignment Role'))
                            ->options($this->assignmentRoleOptions())
                            ->nullable()
                            ->default(fn (): ?string => $user->locationAssignments()
                                ->where('tenant_id', Filament::getTenant()?->id)
                                ->first()?->assignment_role),
                        Checkbox::make('receives_alerts')
                            ->label(__('Receives alerts'))
                            ->default(true),
                        Checkbox::make('receives_tasks')
                            ->label(__('Receives tasks'))
                            ->default(true),
                        Checkbox::make('receives_reports')
                            ->label(__('Receives reports')),
                    ])
                    ->action(function (User $user, array $data): void {
                        $tenant = Filament::getTenant();
                        $selectedIds = $data['location_ids'] ?? [];

                        // Remove assignments for locations no longer selected
                        $user->locationAssignments()
                            ->where('tenant_id', $tenant->id)
                            ->whereNotIn('location_id', $selectedIds)
                            ->delete();

                        // Upsert assignments for selected locations
                        foreach ($selectedIds as $locationId) {
                            LocationUserAssignment::query()->updateOrCreate([
                                'tenant_id' => $tenant->id,
                                'location_id' => $locationId,
                                'user_id' => $user->id,
                            ], [
                                'assignment_role' => $data['assignment_role'] ?? null,
                                'receives_alerts' => (bool) ($data['receives_alerts'] ?? true),
                                'receives_tasks' => (bool) ($data['receives_tasks'] ?? true),
                                'receives_reports' => (bool) ($data['receives_reports'] ?? false),
                                'created_by_user_id' => auth()->id(),
                            ]);
                        }

                        Notification::make()
                            ->title(__('Location access updated.'))
                            ->success()
                            ->send();
                    }),
                Action::make('remove')
                    ->label(__('Remove User'))
                    ->color('danger')
                    ->requiresConfirmation(true)
                    ->visible(function (User $user, TenantService $tenantService) {
                        return $tenantService->canRemoveUser(Filament::getTenant(), $user);
                    })
                    ->action(function (User $user, TenantService $tenantService) {
                        $result = $tenantService->removeUser(Filament::getTenant(), $user);

                        if ($result) {
                            Notification::make()
                                ->title(__('User has been removed.'))
                                ->success()
                                ->send();
                        } else {
                            Notification::make()
                                ->title(__('User could not be removed.'))
                                ->danger()
                                ->send();
                        }
                    }),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    //
                ]),
            ]);
    }

    private function canManageLocationAssignments(User $user): bool
    {
        $tenant = Filament::getTenant();
        $actor = auth()->user();

        if ($tenant === null || $actor === null) {
            return false;
        }

        if ($user->id === $actor->id) {
            return false;
        }

        return app(TenantPermissionService::class)->tenantUserHasPermissionTo(
            $tenant,
            $actor,
            TenancyPermissionConstants::PERMISSION_MANAGE_LOCATION_ASSIGNMENTS,
        );
    }

    private function assignmentRoleOptions(): array
    {
        return collect(LocationUserAssignment::ASSIGNMENT_ROLES)
            ->mapWithKeys(fn (string $role): array => [$role => Str::of($role)->replace('_', ' ')->title()->toString()])
            ->all();
    }

    public function render(): View
    {
        return view('livewire.filament.dashboard.users');
    }
}
