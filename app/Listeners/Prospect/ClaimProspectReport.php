<?php

namespace App\Listeners\Prospect;

use App\Models\User;
use App\Services\Prospects\ProspectReportAccessService;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Registered;

/** The report a visitor continued from stays with the account they create or sign in to. */
class ClaimProspectReport
{
    public function __construct(private readonly ProspectReportAccessService $access) {}

    public function handleRegistered(Registered $event): void
    {
        $this->claim($event->user);
    }

    public function handleLogin(Login $event): void
    {
        $this->claim($event->user);
    }

    private function claim(object $user): void
    {
        $uuid = request()->hasSession() ? request()->session()->get('prospect_conversion.report_uuid') : null;
        if ($user instanceof User && is_string($uuid)) {
            $this->access->claim($user, $uuid);
        }
    }
}
