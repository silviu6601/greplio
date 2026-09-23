<?php

namespace App\Filament\Dashboard\Pages;

use App\Constants\ReputationTaskStatus;
use App\Filament\Dashboard\Resources\ReputationTasks\ReputationTaskResource;
use App\Filament\Dashboard\Support\HasPageHelp;
use App\Models\ReputationTask;
use App\Services\Greplio\ReputationTaskService;
use App\Services\Greplio\Tasks\ReputationTaskCanonicalSource;
use App\Services\Greplio\Tasks\StaffWorkloadBuilder;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Facades\Filament;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;

/**
 * Step 37C — the Team destination shows customer workloads, one row per
 * canonical manager + location + owner. The individual StaffTask records stay
 * intact and are reachable through "All task records".
 */
class StaffTasks extends Page implements HasTable
{
    use HasPageHelp;
    use InteractsWithTable;

    protected string $pageHelpKey = 'staff_tasks';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentCheck;

    protected static string|\UnitEnum|null $navigationGroup = 'Team';

    protected static ?int $navigationSort = 30;

    protected string $view = 'filament.dashboard.pages.staff-tasks';

    public static function getNavigationLabel(): string
    {
        return __('Staff Tasks');
    }

    public function getTitle(): string
    {
        return __('Staff Tasks');
    }

    public function getSubheading(): string|Htmlable|null
    {
        return $this->subheadingWithHelp(__('What your team owns right now, grouped by the Greplio screen that owns the problem.'));
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('allRecords')
                ->label(__('All task records'))
                ->icon(Heroicon::OutlinedListBullet)
                ->color('gray')
                ->url(fn (): string => ReputationTaskResource::getUrl('index', [], true, 'dashboard', tenant: Filament::getTenant())),
        ];
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(fn (): array => $this->workloadRows())
            ->columns([
                TextColumn::make('work')
                    ->label(__('Work'))
                    ->badge()
                    ->color('gray')
                    ->searchable(),
                TextColumn::make('location')
                    ->label(__('Location'))
                    ->searchable(),
                TextColumn::make('item_count')
                    ->label(__('Items'))
                    ->badge()
                    ->color('primary'),
                TextColumn::make('assigned_to')
                    ->label(__('Assigned to'))
                    ->placeholder(__('Unassigned')),
                TextColumn::make('due')
                    ->label(__('Due'))
                    ->color(fn (array $record): string => ($record['overdue'] ?? false) ? 'danger' : 'gray'),
                TextColumn::make('priority')
                    ->label(__('Priority'))
                    ->badge()
                    ->color(fn (array $record): string => match ($record['priority']) {
                        __('Critical') => 'danger',
                        __('High') => 'warning',
                        __('Low') => 'gray',
                        default => 'primary',
                    }),
                TextColumn::make('status')
                    ->label(__('Status'))
                    ->badge()
                    ->color(fn (array $record): string => $record['status'] === __('Overdue') ? 'danger' : 'success'),
            ])
            ->recordActions([
                Action::make('open')
                    ->label(__('Open'))
                    ->icon(Heroicon::ArrowTopRightOnSquare)
                    ->url(fn (array $record): ?string => $record['url'])
                    ->visible(fn (array $record): bool => $record['url'] !== null),
                ActionGroup::make([
                    Action::make('items')
                        ->label(__('View assignments'))
                        ->icon(Heroicon::OutlinedListBullet)
                        ->modalHeading(fn (array $record): string => $record['work'].' — '.$record['location'])
                        ->modalDescription(__('Each assignment is an accountability record. The Greplio screen named above still owns the business truth.'))
                        ->modalSubmitAction(false)
                        ->modalCancelActionLabel(__('Close'))
                        ->schema(fn (array $record): array => $this->assignmentSchema($record)),
                    Action::make('assignToMe')
                        ->label(__('Assign to me'))
                        ->icon(Heroicon::OutlinedUserPlus)
                        ->visible(fn (): bool => $this->canManage())
                        ->action(function (array $record): void {
                            foreach ($record['task_ids'] as $taskId) {
                                $task = $this->task($taskId);

                                if ($task !== null) {
                                    $task->update(['assigned_to_user_id' => auth()->id()]);
                                }
                            }

                            Notification::make()
                                ->title(__('Assignments moved to you.'))
                                ->success()
                                ->send();
                        }),
                    Action::make('complete')
                        ->label(__('Mark assignment complete'))
                        ->icon(Heroicon::OutlinedCheckCircle)
                        ->requiresConfirmation()
                        ->modalDescription(__('This closes the assignment only. It never resolves the review, customer issue or profile problem itself.'))
                        ->visible(fn (): bool => $this->canManage())
                        ->action(function (array $record): void {
                            $service = app(ReputationTaskService::class);

                            foreach ($record['task_ids'] as $taskId) {
                                $task = $this->task($taskId);

                                if ($task !== null && $task->status !== ReputationTaskStatus::COMPLETED) {
                                    $service->markComplete(Filament::getTenant(), $task, null, auth()->user(), (string) __('Closed from the Staff Tasks workload.'));
                                }
                            }

                            Notification::make()
                                ->title(__('Assignments marked complete.'))
                                ->success()
                                ->send();
                        }),
                    Action::make('skip')
                        ->label(__('Skip'))
                        ->icon(Heroicon::OutlinedNoSymbol)
                        ->requiresConfirmation()
                        ->visible(fn (): bool => $this->canManage())
                        ->action(function (array $record): void {
                            $service = app(ReputationTaskService::class);

                            foreach ($record['task_ids'] as $taskId) {
                                $task = $this->task($taskId);

                                if ($task !== null) {
                                    $service->markSkipped(Filament::getTenant(), $task);
                                }
                            }

                            Notification::make()
                                ->title(__('Assignments skipped.'))
                                ->success()
                                ->send();
                        }),
                    Action::make('editManual')
                        ->label(__('Edit task'))
                        ->icon(Heroicon::OutlinedPencilSquare)
                        ->visible(fn (array $record): bool => $record['work_key'] === StaffWorkloadBuilder::WORK_MANUAL && $this->canManage())
                        ->url(fn (array $record): string => ReputationTaskResource::getUrl('edit', ['record' => $record['task_ids'][0]], true, 'dashboard', tenant: Filament::getTenant())),
                ])->label(__('More'))->icon(Heroicon::EllipsisHorizontal)->button(),
            ])
            ->paginated([10, 25, 50])
            ->defaultPaginationPageOption(25)
            ->emptyStateHeading(__('Nothing waiting'))
            ->emptyStateDescription(__('Every open assignment has been handled. Completed work stays in All task records.'));
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function workloadRows(): array
    {
        $tenant = Filament::getTenant();

        if ($tenant === null) {
            return [];
        }

        return app(StaffWorkloadBuilder::class)->rows($tenant, null);
    }

    /**
     * @param  array<string, mixed>  $record
     * @return array<int, TextEntry>
     */
    private function assignmentSchema(array $record): array
    {
        $tasks = ReputationTask::query()
            ->whereIn('id', $record['task_ids'])
            ->orderBy('due_at')
            ->get();

        $entries = [];

        foreach ($tasks as $task) {
            $source = app(ReputationTaskCanonicalSource::class)->resolve($task);

            $entries[] = TextEntry::make('task_'.$task->getKey())
                ->label($source['label'].' · '.(string) ($record['location'] ?? '—'))
                ->state((string) $task->title.' — '.(string) ($record['assigned_to'] ?? __('Unassigned')));
        }

        return $entries;
    }

    private function task(int $taskId): ?ReputationTask
    {
        $tenant = Filament::getTenant();

        if ($tenant === null) {
            return null;
        }

        return ReputationTask::query()
            ->where('tenant_id', $tenant->id)
            ->find($taskId);
    }

    private function canManage(): bool
    {
        $tenant = Filament::getTenant();

        return $tenant !== null && auth()->user()?->canAccessTenant($tenant) === true;
    }

    public static function canAccess(): bool
    {
        return Filament::getTenant() !== null
            && auth()->user()?->canAccessTenant(Filament::getTenant()) === true;
    }
}
