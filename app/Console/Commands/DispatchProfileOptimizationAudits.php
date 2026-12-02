<?php

namespace App\Console\Commands;

use App\Models\BusinessAiState;
use App\Models\Location;
use App\Services\ProfileOptimization\ProfileOptimizationService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('profile-optimization:dispatch-audits')]
#[Description('Dispatch due profile optimization audits without running paid work in the scheduler.')]
class DispatchProfileOptimizationAudits extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(ProfileOptimizationService $optimization): int
    {
        $staleBefore = now()->subHours(2);
        BusinessAiState::query()
            ->where('status', 'active')
            ->where('profile_audit_status', 'running')
            ->where('updated_at', '<', $staleBefore)
            ->update([
                'profile_audit_status' => 'idle',
                'next_profile_audit_at' => now(),
            ]);

        $dispatched = 0;
        BusinessAiState::query()
            ->where('status', 'active')
            ->whereNotIn('profile_audit_status', ['queued', 'running'])
            ->where(function ($query): void {
                $query->whereNull('next_profile_audit_at')->orWhere('next_profile_audit_at', '<=', now());
            })
            ->orderBy('id')
            ->chunkById(100, function ($states) use ($optimization, &$dispatched): void {
                foreach ($states as $state) {
                    $location = Location::query()->find($state->location_id);

                    if ($location === null) {
                        continue;
                    }

                    try {
                        $optimization->requestAudit($location, 'scheduled');
                        $dispatched++;
                    } catch (\Throwable) {
                        $state->forceFill([
                            'profile_audit_status' => 'failed',
                            'next_profile_audit_at' => now()->addDay(),
                        ])->save();
                    }
                }
            });

        $this->line("Dispatched {$dispatched} profile optimization audit(s).");

        return self::SUCCESS;
    }
}
