<?php

namespace App\Filament\Dashboard\Resources\Invitations\Pages;

use App\Filament\Dashboard\Resources\Invitations\InvitationResource;
use App\Filament\Dashboard\Support\HasPageHelp;
use App\Services\Greplio\PendingInvitationLocationAssignmentService;
use App\Services\TenantService;
use Filament\Facades\Filament;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class CreateInvitation extends CreateRecord
{
    use HasPageHelp;

    protected string $pageHelpKey = 'invitations_create';

    protected static string $resource = InvitationResource::class;

    public function getSubheading(): string|Htmlable|null
    {
        return $this->subheadingWithHelp(__('Invite a team member, choose their workspace role, and optionally limit access to specific locations.'));
    }

    protected function handleRecordCreation(array $data): Model
    {
        $emails = preg_split('/[\s,]+/', $data['email'], -1, PREG_SPLIT_NO_EMPTY);
        $lastInvitation = null;

        foreach ($emails as $email) {
            $individualData = $data;
            $individualData['email'] = trim($email);
            $individualData['token'] = Str::random(60);
            $individualData['uuid'] = (string) Str::uuid();
            $individualData['expires_at'] = now()->addDays(7);
            $individualData['user_id'] = auth()->id();
            $individualData['tenant_id'] = Filament::getTenant()->id;

            $invitation = static::getModel()::create(collect($individualData)->only([
                'email',
                'token',
                'uuid',
                'expires_at',
                'user_id',
                'tenant_id',
                'role',
                'team_id',
            ])->all());

            app(PendingInvitationLocationAssignmentService::class)->storeForInvitation($invitation, $data, auth()->user());

            /** @var TenantService $tenantService */
            $tenantService = app(TenantService::class);
            $tenantService->handleAfterInvitationCreated($invitation);

            $lastInvitation = $invitation;
        }

        return $lastInvitation;
    }
}
