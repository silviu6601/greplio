<?php

namespace App\Filament\Dashboard\Resources\Invitations\Pages;

use App\Filament\Dashboard\Resources\Invitations\InvitationResource;
use App\Filament\Dashboard\Support\HasPageHelp;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListInvitations extends ListRecords
{
    use HasPageHelp;

    protected string $pageHelpKey = 'invitations';

    protected static string $resource = InvitationResource::class;

    public function getSubheading(): ?string
    {
        return __('Invite teammates and choose their workspace role.');
    }

    protected function getHeaderActions(): array
    {
        return [
            $this->getHowItWorksHeaderAction(),
            CreateAction::make(),
        ];
    }
}
