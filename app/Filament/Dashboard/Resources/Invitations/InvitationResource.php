<?php

namespace App\Filament\Dashboard\Resources\Invitations;

use App\Constants\InvitationStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\Invitations\Actions\ResendInvitationAction;
use App\Filament\Dashboard\Resources\Invitations\Pages\CreateInvitation;
use App\Filament\Dashboard\Resources\Invitations\Pages\EditInvitation;
use App\Filament\Dashboard\Resources\Invitations\Pages\ListInvitations;
use App\Models\Invitation;
use App\Models\Location;
use App\Models\LocationUserAssignment;
use App\Models\PendingInvitationLocationAssignment;
use App\Services\Greplio\PendingInvitationLocationAssignmentService;
use App\Services\TenantPermissionService;
use App\Services\TenantService;
use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

class InvitationResource extends Resource
{
    public const STATUS_FILTER_ACTIVE = 'active';

    public const STATUS_FILTER_EXPIRED = 'expired';

    public const STATUS_FILTER_ACCEPTED = 'accepted';

    public const STATUS_FILTER_DECLINED = 'declined';

    public const STATUS_FILTER_ALL = 'all';

    protected static ?string $model = Invitation::class;

    protected static string|null|BackedEnum $navigationIcon = Heroicon::Plus;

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
                    /* “Invite again” from an expired invitation prefills the same address. */
                    ->default(fn (): ?string => request()->query('email'))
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
                    ->description(__('Optionally choose which locations this invited user can see and receive notifications for. Assigned staff will only see tasks and notifications for selected locations. Greplio does not auto-post or auto-reply. After they accept the invitation, configure working hours in Working Hours.'))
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
            ->description(__('Everyone you have invited, what they will be able to access and what still needs an answer.'))
            ->columns([
                TextColumn::make('email')
                    ->label(__('Person / Email'))
                    ->searchable(),
                TextColumn::make('role')
                    ->label(__('Workspace role'))
                    ->default('-')
                    ->formatStateUsing(fn ($state): string => filled($state) ? Str::of((string) $state)->title()->toString() : '-')
                    ->sortable(),
                TextColumn::make('location_access')
                    ->label(__('Location access'))
                    ->state(fn (Invitation $record): string => self::locationAccessLabel($record)),
                TextColumn::make('created_at')
                    ->label(__('Sent'))
                    ->dateTime()
                    ->sortable(),
                TextColumn::make('status')
                    ->label(__('Status'))
                    ->badge()
                    ->state(fn (Invitation $record): string => self::statusLabel($record))
                    ->color(fn (Invitation $record): string => self::statusColor($record)),
                TextColumn::make('team_id')
                    ->label(__('Team'))
                    ->default('-')
                    ->formatStateUsing(function ($state, $record) {
                        return $record->team?->name ?? '-';
                    })
                    ->visible(fn (): bool => config('app.teams_enabled', false))
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label(__('Status'))
                    ->options([
                        self::STATUS_FILTER_ACTIVE => __('Pending'),
                        self::STATUS_FILTER_EXPIRED => __('Expired'),
                        self::STATUS_FILTER_ACCEPTED => __('Accepted'),
                        self::STATUS_FILTER_DECLINED => __('Declined'),
                        self::STATUS_FILTER_ALL => __('All invitations'),
                    ])
                    /*
                     * Active invitations are the customer's job, so they are the
                     * default view. Accepted and expired rows are history and stay
                     * one click away rather than competing with live work.
                     */
                    ->default(self::STATUS_FILTER_ACTIVE)
                    ->query(function (Builder $query, array $data): Builder {
                        return match ($data['value'] ?? self::STATUS_FILTER_ACTIVE) {
                            self::STATUS_FILTER_EXPIRED => $query
                                ->where('status', InvitationStatus::PENDING->value)
                                ->where('expires_at', '<=', now()),
                            self::STATUS_FILTER_ACCEPTED => $query
                                ->where('status', InvitationStatus::ACCEPTED->value),
                            self::STATUS_FILTER_DECLINED => $query
                                ->where('status', InvitationStatus::REJECTED->value),
                            self::STATUS_FILTER_ALL => $query,
                            default => $query
                                ->where('status', InvitationStatus::PENDING->value)
                                ->where('expires_at', '>', now()),
                        };
                    }),
            ])
            ->recordActions([
                ResendInvitationAction::make(),
                Action::make('copyInvitationLink')
                    ->label(__('Copy invitation link'))
                    ->icon(Heroicon::Square2Stack)
                    ->color('gray')
                    ->visible(fn (Invitation $record): bool => self::isActive($record))
                    ->modalHeading(__('Invitation link'))
                    ->modalDescription(__('This is the same link the invitation email contains. The person can only join with this email address.'))
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel(__('Close'))
                    ->schema([
                        TextInput::make('invitation_link')
                            ->label(__('Invitation link'))
                            ->readOnly()
                            ->default(fn (Invitation $record): string => self::invitationUrl($record)),
                    ]),
                Action::make('inviteAgain')
                    ->label(__('Invite again'))
                    ->icon(Heroicon::ArrowPathRoundedSquare)
                    ->color('gray')
                    ->visible(fn (Invitation $record): bool => self::isExpired($record))
                    ->url(fn (Invitation $record): string => self::getUrl('create', ['email' => $record->email], true, 'dashboard', tenant: Filament::getTenant())),
                DeleteAction::make()
                    ->label(__('Revoke invitation'))
                    ->modalHeading(__('Revoke invitation'))
                    ->modalDescription(__('The invitation link stops working straight away. You can invite the same person again later.'))
                    ->successNotificationTitle(__('Invitation revoked.')),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ])
            ->emptyStateHeading(fn (): string => __('No pending invitations'))
            ->emptyStateDescription(fn (): string => self::emptyStateDescription());
    }

    /**
     * An empty default view must still tell the customer what is there to do:
     * expired and accepted invitations stay one filter click away.
     */
    private static function emptyStateDescription(): string
    {
        $expired = self::pendingQuery()->where('expires_at', '<=', now())->count();

        if ($expired === 0) {
            return (string) __('Everyone you invited has accepted, or no invitation has been sent yet.');
        }

        return trans_choice(
            ':count expired invitation still needs a new invite — switch the Status filter to Expired.|:count expired invitations still need a new invite — switch the Status filter to Expired.',
            $expired,
            ['count' => $expired],
        );
    }

    private static function pendingQuery(): Builder
    {
        return Invitation::query()
            ->where('tenant_id', Filament::getTenant()?->getKey())
            ->where('status', InvitationStatus::PENDING->value);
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

    /**
     * The list shows the whole invitation history for the tenant; the default
     * status filter keeps the live work first and the history secondary.
     */
    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->where('tenant_id', Filament::getTenant()->id);
    }

    public static function isActive(Invitation $invitation): bool
    {
        return $invitation->status === InvitationStatus::PENDING->value
            && $invitation->expires_at !== null
            && Carbon::parse($invitation->expires_at)->isFuture();
    }

    public static function isExpired(Invitation $invitation): bool
    {
        return $invitation->status === InvitationStatus::PENDING->value
            && $invitation->expires_at !== null
            && Carbon::parse($invitation->expires_at)->isPast();
    }

    public static function invitationUrl(Invitation $invitation): string
    {
        return route('invitations', ['invitation_uuid' => $invitation->uuid]);
    }

    public static function statusLabel(Invitation $invitation): string
    {
        if ($invitation->status === InvitationStatus::ACCEPTED->value) {
            return __('Accepted');
        }

        if ($invitation->status === InvitationStatus::REJECTED->value) {
            return __('Declined');
        }

        return self::isExpired($invitation) ? __('Expired') : __('Pending');
    }

    public static function statusColor(Invitation $invitation): string
    {
        if ($invitation->status === InvitationStatus::ACCEPTED->value) {
            return 'success';
        }

        if ($invitation->status === InvitationStatus::REJECTED->value) {
            return 'danger';
        }

        return self::isExpired($invitation) ? 'gray' : 'warning';
    }

    /**
     * The access the invitation carries once it is accepted. Only customer
     * facing wording: no ids, roles or provider terms.
     */
    public static function locationAccessLabel(Invitation $invitation): string
    {
        $names = Location::query()
            ->whereIn('id', PendingInvitationLocationAssignment::query()
                ->where('invitation_id', $invitation->getKey())
                ->whereNotNull('location_id')
                ->pluck('location_id'))
            ->orderBy('name')
            ->pluck('name');

        if ($names->isEmpty()) {
            return (string) __('Not set — follows workspace role');
        }

        return $names->count() <= 2
            ? $names->implode(', ')
            : trans_choice(':count location|:count locations', $names->count(), ['count' => $names->count()]);
    }

    public static function locationAssignmentRoleOptions(): array
    {
        return collect(LocationUserAssignment::ASSIGNMENT_ROLES)
            ->mapWithKeys(fn (string $role): array => [$role => Str::of($role)->replace('_', ' ')->title()->toString()])
            ->all();
    }
}
