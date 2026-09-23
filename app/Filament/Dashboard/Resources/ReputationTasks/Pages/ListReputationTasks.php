<?php

namespace App\Filament\Dashboard\Resources\ReputationTasks\Pages;

use App\Constants\ReputationTaskStatus;
use App\Filament\Dashboard\Resources\ReputationTasks\ReputationTaskResource;
use App\Filament\Dashboard\Support\HasPageHelp;
use App\Services\Greplio\Tasks\ReputationTaskCanonicalSource;
use Filament\Actions\CreateAction;
use Filament\Facades\Filament;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;

class ListReputationTasks extends ListRecords
{
    use HasPageHelp;

    protected string $pageHelpKey = 'staff_tasks';

    protected static string $resource = ReputationTaskResource::class;

    public function getSubheading(): string|Htmlable|null
    {
        return $this->subheadingWithHelp(__('What your team needs to do. Every task points at the Greplio screen that owns the business problem.'));
    }

    /**
     * Step 37B — an action queue instead of a database table.
     *
     * @return array<string, Tab>
     */
    public function getTabs(): array
    {
        $staleIds = $this->staleTaskIds();

        return [
            'needs_attention' => Tab::make(__('Needs attention'))
                ->modifyQueryUsing(fn (Builder $query): Builder => $query
                    ->whereNotIn('status', [ReputationTaskStatus::COMPLETED, ReputationTaskStatus::SKIPPED])
                    ->when($staleIds !== [], fn (Builder $query): Builder => $query->whereNotIn('id', $staleIds))),
            'upcoming' => Tab::make(__('Upcoming'))
                ->modifyQueryUsing(fn (Builder $query): Builder => $query
                    ->whereIn('status', [ReputationTaskStatus::OPEN, ReputationTaskStatus::IN_PROGRESS])
                    ->whereNotNull('due_at')
                    ->where('due_at', '>', now())),
            'completed' => Tab::make(__('Completed'))
                ->modifyQueryUsing(fn (Builder $query): Builder => $query
                    ->whereIn('status', [ReputationTaskStatus::COMPLETED, ReputationTaskStatus::SKIPPED])),
            'all' => Tab::make(__('All tasks')),
        ];
    }

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }

    /**
     * @return array<int, int>
     */
    private function staleTaskIds(): array
    {
        $tenant = Filament::getTenant();

        if ($tenant === null) {
            return [];
        }

        return app(ReputationTaskCanonicalSource::class)->staleTaskIds($tenant);
    }
}
