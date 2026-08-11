<?php

namespace App\Filament\Dashboard\Resources\ReputationTasks\Pages;

use App\Filament\Dashboard\Resources\ReputationTasks\ReputationTaskResource;
use App\Filament\Dashboard\Support\HasPageHelp;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Contracts\Support\Htmlable;

class ListReputationTasks extends ListRecords
{
    use HasPageHelp;

    protected string $pageHelpKey = 'staff_tasks';

    protected static string $resource = ReputationTaskResource::class;

    public function getSubheading(): string|Htmlable|null
    {
        return $this->subheadingWithHelp(__('Assign and track reputation, review, and Google profile tasks for your team.'));
    }

    protected function getHeaderActions(): array
    {
        return [
            $this->getHowItWorksHiddenAction(),
            CreateAction::make(),
        ];
    }
}
