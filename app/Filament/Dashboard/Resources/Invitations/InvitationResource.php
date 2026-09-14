<?php

namespace App\Filament\Dashboard\Resources\Invitations;

use App\Constants\InvitationStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\Invitations\Actions\ResendInvitationAction;
use App\Filament\Dashboard\Resources\Invitations\Pages\CreateInvitation;
use App\Filament\Dashboard\Resources\Invitations\Pages\EditInvitation;
use App\Filament\Dashboard\Resources\Invitations\Pages\ListInvitations;
use App\Mapper\InvitationStatusMapper;
use App\Models\Invitation;
use App\Models\LocationUserAssignment;
use App\Services\Greplio\PendingInvitationLocationAssignmentService;
use App\Services\TenantPermissionService;
use App\Services\TenantService;
use BackedEnum;
use Closure;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class InvitationResource extends Resource
{
    protected static ?string $model = Invitation::class;

    protected static string|null|BackedEnum $navigationIcon = Heroicon::Plus;

    /** Step 24H.3 — surfaced inside the Members destination; route preserved. */
    protected static bool $shouldRegisterNavigation = false;

    protected static ?int $navigationSort = 20;

    public static function getNavigationGroup(): ?string
    {
        return __('Team');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Textarea::make('email')
                    ->label(__('Emails'))
                    ->placeholder(__('email1@example.com, email2@example.com'))
                    ->required()
                    ->helperText(__('Enter email addresses separated by commas or new lines.'))
                    ->rules([
                        fn (): Closure => function (string $attribute, $value, Closure $fail) {
                            $emails = preg_split('/[\s,]+/', $value, -1, PREG_SPLIT_NO_EMPTY);

                            if (empty($emails)) {
                                $fail(__('Please enter at least one email address.'));

                                return;
                            }

                            foreach ($emails as $email) {
                                $email = trim($email);
                                if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                                    $fail(__('The email :email is invalid.', ['email' => $email]));

                                    continue;
                                }

                                // if there is a user with this email address in the tenant and status is pending and expires_at is greater than now, fail
                                if (
                                    Filament::getTenant()->invitations()
                                        ->where('email', $email)
                                        ->where('status', InvitationStatus::PENDING->value)
                                        ->where('expires_at', '>', now())
                                        ->exists()
                                ) {
                                    $fail(__('The email :email has already been invited.', ['email' => $email]));
                                }

                                if (Filament::getTenant()->users()->where('email', $email)->exists()) {
                                    $fail(__('The user with email :email is already in the team.', ['email' => $email]));
                                }
                            }

                            /** @var TenantService $tenantService */
                            $tenantService = app(TenantService::class);

                            if (! $tenantService->canInviteUsers(Filament::getTenant(), count($emails))) {
                                $fail(__('You have reached the maximum number of users allowed for your subscription.'));
                            }
                        },
                    ]),
                Select::make('role')
                    ->options(function (TenantPermissionService $tenantPermissionService) {
                        return $tenantPermissionService->getAllAvailableTenantRolesForDisplay(Filament::getTenant());
                    })
                    ->default(TenancyPermissionConstants::ROLE_USER)
                    ->label(__('Workspace role'))
                    ->helperText(__('Controls general Greplio workspace permissions. For location-specific access, use the section below.')),
                Select::make('team_id')
                    ->label(__('Team'))
                    ->visible(fn (): bool => config('app.teams_enabled', false))
                    ->helperText(__('Select the team to which the user will be invited.'))
                    ->options(function () {
                        return Filament::getTenant()->teams()->pluck('name', 'id')->toArray();
                    }),
                Section::make(__('Greplio location access'))
                    ->description(__('Optionally choose which locations this invited user can see and receive notifications for. Assigned staff will only see tasks and notifications for selected locations. Greplio does not auto-post or auto-reply. After they accept the invitation, configure working hours in Staff Schedules.'))
                    ->visible(fn (): bool => app(PendingInvitationLocationAssignmentService::class)->canManage(auth()->user(), Filament::getTenant()))
                    ->schema([
                        Checkbox::make('greplio_assign_all_locations')
                            ->label(__('Assign all locations?'))
                            ->helperText(__('All-location access is controlled by SaaSykit role permissions. This will not create fake per-location assignments.'))
                            ->live(),
                        Select::make('greplio_location_ids')
                            ->label(__('Assigned locations'))
                            ->options(fn (): array => Filament::getTenant()
                                ->locations()
                                ->orderBy('name')
                                ->pluck('name', 'id')
                                ->toArray())
                            ->multiple()
                            ->searchable()
                            ->preload()
                            ->visible(fn (Get $get): bool => ! (bool) $get('greplio_assign_all_locations')),
                        Select::make('greplio_team_ids')
                            ->label(__('Assigned teams'))
                            ->options(fn (): array => Filament::getTenant()
                                ->teams()
                                ->orderBy('name')
                                ->pluck('name', 'id')
                                ->toArray())
                            ->multiple()
                            ->searchable()
                            ->preload()
                            ->visible(fn (Get $get): bool => config('app.teams_enabled', false) && ! (bool) $get('greplio_assign_all_locations')),
                        Grid::make(2)
                            ->schema([
                                Select::make('greplio_assignment_role')
                                    ->label(__('Location access level'))
                                    ->helperText(__('Controls what this user can do for the selected locations only.'))
                                    ->options(self::locationAssignmentRoleOptions())
                                    ->nullable(),
                                Checkbox::make('greplio_receives_alerts')
                                    ->label(__('Receives alerts'))
                                    ->default(true),
                                Checkbox::make('greplio_receives_tasks')
                                    ->label(__('Receives tasks'))
                                    ->default(true),
                                Checkbox::make('greplio_receives_reports')
                                    ->label(__('Receives reports')),
                                Checkbox::make('greplio_is_primary')
                                    ->label(__('Primary contact')),
                            ]),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->description(__('Send invitations to people to join your workspace.'))
            ->columns([
                TextColumn::make('email')
                    ->searchable(),
                TextColumn::make('user_id')
                    ->label(__('Inviter'))
                    ->formatStateUsing(function ($state, $record) {
                        return $record->user->name;
                    })
                    ->sortable(),
                TextColumn::make('status')
                    ->label(__('Status'))
                    ->badge()
                    ->formatStateUsing(function ($state, InvitationStatusMapper $invitationStatusMapper) {
                        return $invitationStatusMapper->mapForDisplay($state);
                    }),
                TextColumn::make('team_id')
                    ->label(__('Team'))
                    ->default('-')
                    ->formatStateUsing(function ($state, $record) {
                        return $record->team?->name ?? '-';
                    })
                    ->visible(fn (): bool => config('app.teams_enabled', false))
                    ->sortable(),
                TextColumn::make('role')
                    ->label(__('Workspace role'))
                    ->default('-')
                    ->formatStateUsing(function ($state) {
                        return Str::of($state)->title();
                    })
                    ->sortable(),
                TextColumn::make('expires_at')
                    ->label(__('Expires At'))
                    ->dateTime()
                    ->sortable(),
                TextColumn::make('created_at')
                    ->label(__('Created At'))
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                //
            ])
            ->recordActions([
                DeleteAction::make(),
                ResendInvitationAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ]);
    }

    public static function getRelations(): array
    {
        return [
            //
        ];
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canAccess(): bool
    {
        /** @var TenantPermissionService $tenantPermissionService */
        $tenantPermissionService = app(TenantPermissionService::class); // a bit ugly, but this is the Filament way :/

        return config('app.allow_tenant_invitations', false) && $tenantPermissionService->tenantUserHasPermissionTo(
            Filament::getTenant(),
            auth()->user(),
            TenancyPermissionConstants::PERMISSION_INVITE_MEMBERS,
        );
    }

    public static function getPages(): array
    {
        return [
            'index' => ListInvitations::route('/'),
            'create' => CreateInvitation::route('/create'),
            'edit' => EditInvitation::route('/{record}/edit'),
        ];
    }

    public static function getNavigationLabel(): string
    {
        return __('Invitations');
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->where('tenant_id', Filament::getTenant()->id)->where('expires_at', '>', now())->where('status', InvitationStatus::PENDING->value);
    }

    public static function locationAssignmentRoleOptions(): array
    {
        return collect(LocationUserAssignment::ASSIGNMENT_ROLES)
            ->mapWithKeys(fn (string $role): array => [$role => Str::of($role)->replace('_', ' ')->title()->toString()])
            ->all();
    }
}
