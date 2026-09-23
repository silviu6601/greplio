<?php

namespace App\Filament\Dashboard\Resources\ReputationTasks;

use App\Constants\ReputationTaskStatus;
use App\Constants\ReputationTaskType;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\ReputationTasks\Pages\CreateReputationTask;
use App\Filament\Dashboard\Resources\ReputationTasks\Pages\EditReputationTask;
use App\Filament\Dashboard\Resources\ReputationTasks\Pages\ListReputationTasks;
use App\Filament\Dashboard\Support\LocationScopedDashboardResource;
use App\Models\ReputationTask;
use App\Models\User;
use App\Services\Greplio\Access\LocationAccessService;
use App\Services\Greplio\AlertNotificationDispatcherService;
use App\Services\Greplio\GreplioAlertService;
use App\Services\Greplio\ReputationTaskService;
use App\Services\Greplio\Tasks\ReputationTaskCanonicalSource;
use App\Services\Greplio\Tasks\ReputationTaskEscalationService;
use App\Services\TenantPermissionService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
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
use Illuminate\Support\Carbon;

class ReputationTaskResource extends Resource
{
    protected static ?string $model = ReputationTask::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentCheck;

    protected static ?int $navigationSort = 30;

    /** Step 37C — the Team destination is the workload page; this stays the record history. */
    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $recordTitleAttribute = 'title';

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(__('Staff Task'))
                    ->schema([
                        Grid::make(2)
                            ->schema([
                                Select::make('location_id')
                                    ->label(__('Location'))
                                    ->options(fn () => LocationScopedDashboardResource::locationOptions())
                                    ->searchable()
                                    ->live()
                                    ->required(),
                                Select::make('task_type')
                                    ->label(__('Task Type'))
                                    ->options(ReputationTaskType::options())
                                    ->default(ReputationTaskType::REPLY_TO_REVIEWS)
                                    ->required(),
                                Select::make('status')
                                    ->label(__('Status'))
                                    ->options(ReputationTaskStatus::options())
                                    ->default(ReputationTaskStatus::OPEN)
                                    ->required(),
                                Select::make('assigned_to_user_id')
                                    ->label(__('Assigned To'))
                                    ->options(fn (Get $get) => self::assignableUserOptions($get('location_id') !== null ? (int) $get('location_id') : null))
                                    ->searchable()
                                    ->helperText(__('Assigned users will receive reminders based on notification settings.')),
                                Select::make('metadata.priority')
                                    ->label(__('Priority'))
                                    ->options([
                                        'low' => __('Low'),
                                        'normal' => __('Normal'),
                                        'high' => __('High'),
                                        'critical' => __('Critical'),
                                    ])
                                    ->default('normal')
                                    ->required(),
                                TextInput::make('title')
                                    ->label(__('Title'))
                                    ->helperText(__('Name the task in plain language, such as Reply to the recent 2-star review.'))
                                    ->required()
                                    ->maxLength(255)
                                    ->columnSpanFull(),
                                Textarea::make('description')
                                    ->label(__('Description'))
                                    ->helperText(__('Explain what should be done and what proof is needed.'))
                                    ->rows(3)
                                    ->columnSpanFull(),
                                DateTimePicker::make('due_at')
                                    ->label(__('Due At'))
                                    ->helperText(__('Choose when this follow-up should be finished.')),
                                DateTimePicker::make('completed_at')
                                    ->label(__('Completed At')),
                                TextInput::make('proof_upload_path')
                                    ->label(__('Completion Note / Proof Path'))
                                    ->helperText(__('Paste a short proof note or link after the task is complete.'))
                                    ->placeholder(__('Example: replied in Google Business Profile'))
                                    ->maxLength(255),
                                Textarea::make('completion_note')
                                    ->label(__('Completion Note'))
                                    ->rows(2)
                                    ->columnSpanFull(),
                                Textarea::make('reopen_note')
                                    ->label(__('Reopen Note'))
                                    ->rows(2)
                                    ->columnSpanFull(),
                                TextInput::make('recurrence')
                                    ->label(__('Recurrence'))
                                    ->maxLength(255),
                                TextInput::make('source')
                                    ->label(__('Source'))
                                    ->default('manual')
                                    ->maxLength(255),
                                TextInput::make('source_key')
                                    ->label(__('Source Key'))
                                    ->maxLength(255),
                            ]),
                    ])
                    ->columnSpanFull(),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('title')
                    ->label(__('Task'))
                    ->searchable()
                    ->wrap()
                    ->limit(80),
                TextColumn::make('location.name')
                    ->label(__('Location'))
                    ->searchable()
                    ->sortable(),
                TextColumn::make('assignedToUser.name')
                    ->label(__('Assigned to'))
                    ->placeholder(__('Unassigned'))
                    ->sortable(),
                TextColumn::make('due_at')
                    ->label(__('Due'))
                    ->dateTime(config('app.datetime_format'))
                    ->placeholder('—')
                    ->sortable(),
                TextColumn::make('metadata.priority')
                    ->label(__('Priority'))
                    ->badge()
                    ->state(fn (ReputationTask $record): string => (string) ($record->metadata['priority'] ?? 'normal'))
                    ->formatStateUsing(fn (string $state): string => str($state)->headline()->toString())
                    ->color(fn (string $state): string => self::priorityColor($state))
                    ->sortable(false),
                TextColumn::make('status')
                    ->label(__('Status'))
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => ReputationTaskStatus::options()[$state] ?? str($state)->headline()->toString())
                    ->color(fn (string $state): string => self::statusColor($state))
                    ->sortable(),
                /*
                 * Secondary detail. These columns stay available through the
                 * column manager but never compete with the action queue.
                 */
                TextColumn::make('source')
                    ->label(__('Source'))
                    ->badge()
                    ->placeholder('-')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('task_type')
                    ->label(__('Type'))
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => ReputationTaskType::options()[$state] ?? str($state)->headline()->toString())
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->sortable(),
                TextColumn::make('escalation_level')
                    ->label(__('Escalation'))
                    ->badge()
                    ->state(function (ReputationTask $record): ?string {
                        if ((bool) ($record->metadata['escalated'] ?? false)) {
                            return __('Level :level', ['level' => (int) ($record->metadata['escalation_level'] ?? 1)]);
                        }

                        return null;
                    })
                    ->color(fn (?string $state): string => $state === null ? 'gray' : 'warning')
                    ->placeholder('-')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('last_reminded_at')
                    ->label(__('Last Reminded'))
                    ->state(fn (ReputationTask $record): ?string => $record->metadata['last_reminded_at'] ?? null)
                    ->formatStateUsing(fn (?string $state): string => $state ? Carbon::parse($state)->format(config('app.datetime_format')) : '-')
                    ->placeholder('-')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('completed_at')
                    ->label(__('Completed At'))
                    ->dateTime(config('app.datetime_format'))
                    ->placeholder('-')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('completedBy.name')
                    ->label(__('Completed By'))
                    ->placeholder('-')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('reopened_at')
                    ->label(__('Reopened At'))
                    ->dateTime(config('app.datetime_format'))
                    ->placeholder('-')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('reopenedBy.name')
                    ->label(__('Reopened By'))
                    ->placeholder('-')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('location_id')
                    ->label(__('Location'))
                    ->options(fn () => LocationScopedDashboardResource::locationOptions()),
                SelectFilter::make('task_type')
                    ->label(__('Type'))
                    ->options(ReputationTaskType::options()),
                SelectFilter::make('status')
                    ->label(__('Status'))
                    ->options(ReputationTaskStatus::options()),
            ])
            ->recordActions([
                /*
                 * Step 37B — the canonical manager owns the business truth, so
                 * the first action always points at it.
                 */
                Action::make('openSource')
                    ->label(__('Open'))
                    ->icon(Heroicon::ArrowTopRightOnSquare)
                    ->url(fn (ReputationTask $record): ?string => app(ReputationTaskCanonicalSource::class)->resolve($record)['url'])
                    ->visible(fn (ReputationTask $record): bool => app(ReputationTaskCanonicalSource::class)->resolve($record)['url'] !== null)
                    ->openUrlInNewTab(false)
                    ->tooltip(fn (ReputationTask $record): string => (string) (app(ReputationTaskCanonicalSource::class)->resolve($record)['label'] ?? '')),
                Action::make('assign_to_me')
                    ->label(__('Assign to me'))
                    ->tooltip(__('Take ownership of this task so reminders and accountability point to you.'))
                    ->visible(fn (ReputationTask $record): bool => $record->assigned_to_user_id !== auth()->id() && self::canManageTasks())
                    ->action(function (ReputationTask $record, ReputationTaskService $service): void {
                        $service->updateTask(Filament::getTenant(), $record, [
                            'assigned_to_user_id' => auth()->id(),
                        ], auth()->user());
                    }),
                Action::make('complete')
                    ->label(__('Mark Complete'))
                    ->tooltip(__('Use this after the follow-up is done. Add a short note for the team.'))
                    ->visible(fn (ReputationTask $record): bool => $record->status !== ReputationTaskStatus::COMPLETED && self::canManageTasks())
                    ->schema([
                        TextInput::make('proof_upload_path')
                            ->label(__('Completion Note / Proof Path'))
                            ->helperText(__('Paste a short proof note or link after the task is complete.'))
                            ->placeholder(__('Example: replied in Google Business Profile'))
                            ->maxLength(255),
                        Textarea::make('completion_note')
                            ->label(__('Completion Note'))
                            ->rows(2),
                    ])
                    ->action(fn (ReputationTask $record, ReputationTaskService $service, array $data) => $service->markComplete(Filament::getTenant(), $record, $data['proof_upload_path'] ?? null, auth()->user(), $data['completion_note'] ?? null)),
                Action::make('reopen')
                    ->label(__('Reopen'))
                    ->visible(fn (ReputationTask $record): bool => $record->status === ReputationTaskStatus::COMPLETED && self::canManageTasks())
                    ->schema([
                        Textarea::make('reopen_note')
                            ->label(__('Reopen Note'))
                            ->rows(2),
                    ])
                    ->action(fn (ReputationTask $record, ReputationTaskService $service, array $data) => $service->reopen(Filament::getTenant(), $record, auth()->user(), $data['reopen_note'] ?? null)),
                Action::make('send_reminder')
                    ->label(__('Send reminder now'))
                    ->requiresConfirmation()
                    ->visible(fn (ReputationTask $record): bool => $record->status !== ReputationTaskStatus::COMPLETED && self::canManageTasks())
                    ->action(function (ReputationTask $record, ReputationTaskEscalationService $escalationService, GreplioAlertService $alertService, AlertNotificationDispatcherService $dispatcher): void {
                        $alert = $alertService->generateAlertFromReputationTask($record, force: true);

                        if ($alert !== null && ! $alert->wasRecentlyCreated) {
                            $dispatcher->dispatchAlert($alert);
                        }

                        $escalationService->markReminded($record);

                        Notification::make()
                            ->title(__('Reminder sent.'))
                            ->success()
                            ->send();
                    }),
                Action::make('skip')
                    ->label(__('Skip Task'))
                    ->requiresConfirmation()
                    ->visible(fn (ReputationTask $record): bool => $record->status !== ReputationTaskStatus::SKIPPED && self::canManageTasks())
                    ->action(fn (ReputationTask $record, ReputationTaskService $service) => $service->markSkipped(Filament::getTenant(), $record)),
                EditAction::make()
                    ->visible(fn (): bool => self::canManageTasks()),
                DeleteAction::make()
                    ->visible(fn (ReputationTask $record): bool => auth()->user()?->can('delete', $record) ?? false),
            ])
            ->bulkActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make()
                        ->modalHeading(__('Delete selected records?')),
                ]),
            ])
            ->defaultSort('due_at')
            ->emptyStateHeading(__('No staff tasks yet'))
            ->emptyStateDescription(__('Staff tasks turn reviews, risk alerts, and follow-up work into clear assignments. After reviews are synced or a manager creates a task, assigned users can claim work, complete it, and leave proof or notes here.'));
    }

    public static function getPages(): array
    {
        return [
            'index' => ListReputationTasks::route('/'),
            'create' => CreateReputationTask::route('/create'),
            'edit' => EditReputationTask::route('/{record}/edit'),
        ];
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->with(['location', 'assignedToUser', 'completedBy', 'reopenedBy'])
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
        return __('Team');
    }

    public static function getNavigationLabel(): string
    {
        return __('Staff Tasks');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Staff Tasks');
    }

    public static function getModelLabel(): string
    {
        return __('Staff Task');
    }

    public static function getNavigationBadge(): ?string
    {
        // Step 24A.1 — open task backlog is historical volume; the Dashboard
        // owns the current attention language.
        return null;
    }

    /**
     * Canonical open/overdue task count (product fact; not rendered in
     * navigation).
     */
    public static function openTaskCount(): int
    {
        return ReputationTask::query()
            ->tap(fn (Builder $query): Builder => LocationScopedDashboardResource::scope($query))
            ->whereIn('status', [ReputationTaskStatus::OPEN, ReputationTaskStatus::IN_PROGRESS, ReputationTaskStatus::OVERDUE])
            ->count();
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    private static function canManageTasks(): bool
    {
        if (Filament::getTenant() === null || auth()->user() === null) {
            return false;
        }

        /** @var TenantPermissionService $tenantPermissionService */
        $tenantPermissionService = app(TenantPermissionService::class);

        return $tenantPermissionService->tenantUserHasPermissionTo(
            Filament::getTenant(),
            auth()->user(),
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEWS,
        );
    }

    public static function assignableUserOptions(?int $locationId): array
    {
        $tenant = Filament::getTenant();
        $actor = auth()->user();

        if ($tenant === null || $actor === null || $locationId === null) {
            return [];
        }

        $locationAccess = app(LocationAccessService::class);
        $actorCanAssignAnyTenantUser = $locationAccess->canViewAllLocations($actor, $tenant);

        return $tenant->users()
            ->orderBy('name')
            ->get(['users.id', 'users.name'])
            ->filter(fn (User $user): bool => $actorCanAssignAnyTenantUser || $locationAccess->canAccessLocation($user, $tenant, $locationId))
            ->pluck('name', 'id')
            ->toArray();
    }

    private static function statusColor(string $status): string
    {
        return match ($status) {
            ReputationTaskStatus::COMPLETED => 'success',
            ReputationTaskStatus::OVERDUE => 'danger',
            ReputationTaskStatus::IN_PROGRESS => 'info',
            ReputationTaskStatus::SKIPPED => 'gray',
            default => 'gray',
        };
    }

    private static function priorityColor(string $priority): string
    {
        return match ($priority) {
            'critical' => 'danger',
            'high' => 'warning',
            default => 'gray',
        };
    }
}
