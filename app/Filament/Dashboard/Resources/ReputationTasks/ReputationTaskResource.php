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
use App\Services\Greplio\ReputationTaskService;
use App\Services\TenantPermissionService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class ReputationTaskResource extends Resource
{
    protected static ?string $model = ReputationTask::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentCheck;

    protected static ?int $navigationSort = 10;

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
                                    ->options(fn () => Filament::getTenant()
                                        ->users()
                                        ->orderBy('name')
                                        ->pluck('name', 'users.id')
                                        ->toArray())
                                    ->searchable(),
                                TextInput::make('title')
                                    ->label(__('Title'))
                                    ->required()
                                    ->maxLength(255)
                                    ->columnSpanFull(),
                                Textarea::make('description')
                                    ->label(__('Description'))
                                    ->rows(3)
                                    ->columnSpanFull(),
                                DateTimePicker::make('due_at')
                                    ->label(__('Due At')),
                                DateTimePicker::make('completed_at')
                                    ->label(__('Completed At')),
                                TextInput::make('proof_upload_path')
                                    ->label(__('Completion Note / Proof Path'))
                                    ->maxLength(255),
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
                TextColumn::make('location.name')
                    ->label(__('Location'))
                    ->searchable()
                    ->sortable(),
                TextColumn::make('task_type')
                    ->label(__('Type'))
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => ReputationTaskType::options()[$state] ?? str($state)->headline()->toString())
                    ->sortable(),
                TextColumn::make('title')
                    ->label(__('Title'))
                    ->searchable()
                    ->limit(60),
                TextColumn::make('status')
                    ->label(__('Status'))
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => ReputationTaskStatus::options()[$state] ?? str($state)->headline()->toString())
                    ->sortable(),
                TextColumn::make('escalation_status')
                    ->label(__('Escalation'))
                    ->badge()
                    ->state(function (ReputationTask $record): ?string {
                        if ((bool) ($record->metadata['escalated'] ?? false)) {
                            return __('Escalated');
                        }

                        if (($record->metadata['last_reminded_at'] ?? null) !== null) {
                            return __('Reminder sent');
                        }

                        return null;
                    })
                    ->placeholder('-'),
                TextColumn::make('assignedToUser.name')
                    ->label(__('Assigned To'))
                    ->placeholder('-')
                    ->sortable(),
                TextColumn::make('due_at')
                    ->label(__('Due At'))
                    ->dateTime(config('app.datetime_format'))
                    ->sortable(),
                TextColumn::make('source')
                    ->label(__('Source'))
                    ->badge()
                    ->placeholder('-')
                    ->sortable(),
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
                Action::make('complete')
                    ->label(__('Mark Complete'))
                    ->visible(fn (ReputationTask $record): bool => $record->status !== ReputationTaskStatus::COMPLETED && self::canManageTasks())
                    ->schema([
                        TextInput::make('proof_upload_path')
                            ->label(__('Completion Note / Proof Path'))
                            ->maxLength(255),
                    ])
                    ->action(fn (ReputationTask $record, ReputationTaskService $service, array $data) => $service->markComplete(Filament::getTenant(), $record, $data['proof_upload_path'] ?? null)),
                Action::make('skip')
                    ->label(__('Skip Task'))
                    ->visible(fn (ReputationTask $record): bool => $record->status !== ReputationTaskStatus::SKIPPED && self::canManageTasks())
                    ->action(fn (ReputationTask $record, ReputationTaskService $service) => $service->markSkipped(Filament::getTenant(), $record)),
                EditAction::make()
                    ->visible(fn (): bool => self::canManageTasks()),
            ])
            ->defaultSort('due_at');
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
            ->with(['location', 'assignedToUser'])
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
        return __('Operations');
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
        if (! static::canAccess()) {
            return null;
        }

        $count = ReputationTask::query()
            ->where('tenant_id', Filament::getTenant()->id)
            ->whereIn('status', [ReputationTaskStatus::OPEN, ReputationTaskStatus::IN_PROGRESS, ReputationTaskStatus::OVERDUE])
            ->count();

        return $count > 0 ? (string) $count : null;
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
}
