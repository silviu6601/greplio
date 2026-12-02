<?php

namespace App\Console\Commands;

use App\Models\BusinessAiState;
use App\Services\ProfileGuard\ProfileGuardService;
use Illuminate\Console\Command;

class DispatchProfileGuardScans extends Command
{
    protected $signature = 'profile-guard:dispatch-scans';

    protected $description = 'Queue due read-only Profile Guard scans';

    public function handle(ProfileGuardService $guard): int
    {
        BusinessAiState::query()
            ->with('location')
            ->where('status', 'active')
            ->whereNotIn('profile_guard_status', ['queued', 'running'])
            ->where(fn ($query) => $query->whereNull('next_profile_guard_at')->orWhere('next_profile_guard_at', '<=', now()))
            ->each(function (BusinessAiState $state) use ($guard): void {
                if ($state->location?->isGoogleConnected()) {
                    $guard->request($state->location, 'scheduled');
                }
            });

        return self::SUCCESS;
    }
}
