<?php

namespace App\Services\WeeklyManager;

use App\Models\Location;
use App\Models\ProfileGuardScan;
use App\Models\WeeklyManagerCycle;
use App\Services\ContentManager\ContentManagerService;
use App\Services\ReviewManager\ReviewCenterService;
use Illuminate\Support\Str;

/**
 * Deterministic weekly owner summary assembled from already-available
 * application state. It never invents activity: a healthy location can have
 * no decisions or recommendations this week.
 */
class WeeklyManagerService
{
    public function run(Location $location, string $trigger = 'manual'): WeeklyManagerCycle
    {
        $recent = $location->weeklyManagerCycles()
            ->where('trigger', $trigger)
            ->where('finished_at', '>=', now()->subHours(12))
            ->latest('finished_at')
            ->first();

        if ($recent instanceof WeeklyManagerCycle) {
            return $recent;
        }

        $review = app(ReviewCenterService::class)->overview($location);
        $topics = app(ContentManagerService::class)->topics($location);
        $guard = $location->profileGuardScans()->latest('finished_at')->first();
        $awaitingApproval = $location->businessActions()
            ->whereIn('status', ['awaiting_approval', 'approved'])
            ->count();
        $completed = $location->businessActions()
            ->whereIn('execution_status', ['applied_verified', 'applied_verified_simulated', 'submitted_awaiting_google_review'])
            ->count();

        $attention = [];

        if ($awaitingApproval > 0) {
            $attention[] = $awaitingApproval.' profile decision(s) need your attention.';
        }

        if ($guard instanceof ProfileGuardScan && $guard->risk_level === 'high') {
            $attention[] = 'Profile Guard found a high-priority change to review.';
        }

        $summary = [
            'reviews' => [
                'unanswered' => (int) ($review['unanswered'] ?? 0),
                'total' => (int) ($review['total_imported'] ?? 0),
                'needs_attention' => (int) ($review['needs_attention'] ?? 0),
            ],
            'content_topics' => $topics->count(),
            'profile_guard_risk' => $guard?->risk_level,
            'awaiting_approval' => $awaitingApproval,
            'completed_actions' => $completed,
            'attention' => $attention,
            'quiet' => $attention === [],
        ];
        $activity = [
            'review_sync_checked' => true,
            'profile_guard_checked' => $guard instanceof ProfileGuardScan,
            'content_topics_reviewed' => true,
            'provider_calls' => 0,
            'cost_usd' => 0.0,
            'cost_basis' => 'no_charge',
            'trigger' => $trigger,
        ];

        return $location->weeklyManagerCycles()->create([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->getKey(),
            'status' => 'completed',
            'trigger' => $trigger,
            'summary' => $summary,
            'activity' => $activity,
            'started_at' => now(),
            'finished_at' => now(),
        ]);
    }
}
