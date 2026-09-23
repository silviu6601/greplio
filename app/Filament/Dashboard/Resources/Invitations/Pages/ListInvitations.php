<?php

namespace App\Filament\Dashboard\Resources\Invitations\Pages;

use App\Filament\Dashboard\Resources\Invitations\InvitationResource;
use App\Filament\Dashboard\Support\HasPageHelp;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Contracts\Support\Htmlable;

class ListInvitations extends ListRecords
{
    use HasPageHelp;

    protected string $pageHelpKey = 'invitations';

    protected static string $resource = InvitationResource::class;

    public function getSubheading(): string|Htmlable|null
    {
        return $this->subheadingWithHelp(__('Who you have invited, what they will be able to access and which invitations still need an answer.'));
    }

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
