<?php

namespace App\Filament\Dashboard\Resources\Invitations\Pages;

use App\Filament\Dashboard\Resources\Invitations\InvitationResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListInvitations extends ListRecords
{
    protected static string $resource = InvitationResource::class;

    public function getSubheading(): ?string
    {
        return __('Invite teammates and choose their workspace role.');
    }

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
