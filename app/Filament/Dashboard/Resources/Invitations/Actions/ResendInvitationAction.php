<?php

namespace App\Filament\Dashboard\Resources\Invitations\Actions;

use App\Constants\InvitationStatus;
use App\Models\Invitation;
use App\Services\TenantService;
use Filament\Actions\Action;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Log;

class ResendInvitationAction extends Action
{
    public static function getDefaultName(): ?string
    {
        return 'resendInvitation';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this
            ->label(__('Resend invitation'))
            ->icon(Heroicon::ArrowPath)
            ->color('gray')
            ->visible(fn (Invitation $record): bool => $record->status === InvitationStatus::PENDING->value)
            ->action(function (Invitation $record): void {
                /** @var TenantService $tenantService */
                $tenantService = app(TenantService::class);

                try {
                    $tenantService->handleAfterInvitationCreated($record);

                    Log::info('Invitation email resent.', [
                        'invitation_id' => $record->id,
                        'email' => $record->email,
                        'tenant_id' => $record->tenant_id,
                    ]);
                } catch (\Throwable $e) {
                    Log::error('Failed to resend invitation email.', [
                        'invitation_id' => $record->id,
                        'email' => $record->email,
                        'tenant_id' => $record->tenant_id,
                        'error' => $e->getMessage(),
                    ]);

                    throw $e;
                }
            })
            ->successNotificationTitle(__('Invitation email sent.'))
            ->failureNotificationTitle(__('Failed to send invitation email. Please check mail configuration.'));
    }
}
