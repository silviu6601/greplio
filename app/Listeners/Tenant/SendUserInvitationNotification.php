<?php

namespace App\Listeners\Tenant;

use App\Events\Tenant\UserInvitedToTenant;
use App\Mail\Tenant\UserInvitation;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class SendUserInvitationNotification implements ShouldQueue
{
    /**
     * Create the event listener.
     */
    public function __construct()
    {
        //
    }

    /**
     * Handle the event.
     */
    public function handle(UserInvitedToTenant $event): void
    {
        try {
            Mail::to($event->invitation->email)
                ->send(new UserInvitation($event->invitation));
        } catch (\Throwable $e) {
            Log::error('Failed to queue invitation email.', [
                'invitation_id' => $event->invitation->id,
                'email' => $event->invitation->email,
                'tenant_id' => $event->invitation->tenant_id,
                'error' => $e->getMessage(),
            ]);

            throw $e;
        }
    }
}
