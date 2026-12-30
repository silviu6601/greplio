<?php

namespace App\Filament\Admin\Pages;

use App\Services\AiBrain\AiProviderPolicy;
use App\Services\AiBrain\AiTaskCatalogue;
use Filament\Pages\Page;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Collection;

class AiTasks extends Page implements HasTable
{
    use InteractsWithTable;

    protected string $view = 'filament.admin.pages.ai-tasks';

    protected static ?string $slug = 'ai-tasks';

    protected static ?string $navigationLabel = 'AI tasks';

    protected static ?string $title = 'AI tasks';

    protected static ?int $navigationSort = 2;

    public static function getNavigationGroup(): ?string
    {
        return __('AI');
    }

    public static function canAccess(): bool
    {
        return (bool) auth()->user()?->isAdmin();
    }

    public function getSubheading(): ?string
    {
        return __('Every AI operation, what it runs right now and how it last went. Standard for all text AI: :standard.', ['standard' => AiProviderPolicy::PROVIDER.' / '.AiProviderPolicy::MODEL]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(function (?string $search, ?array $filters): Collection {
                return collect(app(AiTaskCatalogue::class)->rows())
                    ->when(filled($search), fn (Collection $rows): Collection => $rows->filter(fn (array $row): bool => str_contains(mb_strtolower($row['name'].' '.$row['task'].' '.$row['module_name'].' '.$row['effective']), mb_strtolower($search))))
                    ->when(filled($filters['status']['value'] ?? null), fn (Collection $rows): Collection => $rows->where('status', $filters['status']['value']));
            })
            ->columns([
                TextColumn::make('name')->label(__('Task'))->description(fn (array $record): string => $record['module_name'].' · '.$record['task'])->searchable()->wrap(),
                TextColumn::make('effective')->label(__('Runs on'))->description(fn (array $record): string => $record['configured']),
                TextColumn::make('version')->label(__('Prompt'))->visibleFrom('xl'),
                TextColumn::make('status_label')->label(__('State'))->badge()->visibleFrom('xl')->color(fn (array $record): string => $record['status'] === 'live' && $record['version'] === __('No active version') ? 'warning' : ['live' => 'success', 'evaluation' => 'info', 'not_called' => 'gray', 'planned' => 'gray'][$record['status']]),
                TextColumn::make('last_success')->label(__('Last success'))->placeholder(__('Never'))->visibleFrom('2xl'),
                TextColumn::make('runs')->label(__('Runs'))->visibleFrom('2xl'),
                TextColumn::make('cost')->label(__('Cost'))->visibleFrom('2xl'),
                TextColumn::make('failure')->label(__('Latest failure'))->placeholder('—')->wrap()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('knowledge')->label(__('Knowledge'))->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('trigger')->label(__('Trigger'))->wrap()->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('status')->label(__('State'))->default('live')->options(['live' => __('In use'), 'evaluation' => __('Evaluation only'), 'not_called' => __('Not called by code'), 'planned' => __('Planned')]),
            ])
            ->recordUrl(fn (array $record): ?string => $record['module'] === null ? null : AiTask::getUrl(['module' => $record['module'], 'task' => $record['task']]))
            ->stackedOnMobile()
            ->paginated(false);
    }
}
