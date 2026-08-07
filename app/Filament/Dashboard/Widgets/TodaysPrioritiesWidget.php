<?php

namespace App\Filament\Dashboard\Widgets;

use App\Models\LocationInitialSetupSyncRun;
use App\Models\LocationSeoEventOpportunity;
use App\Models\LocationSeoSuggestion;
use Filament\Facades\Filament;
use Filament\Widgets\Widget;

class TodaysPrioritiesWidget extends Widget
{
    protected int|string|array $columnSpan = 'full';

    protected string $view = 'filament.dashboard.widgets.todays-priorities';

    protected function getViewData(): array
    {
        $tenantId = Filament::getTenant()?->id;
        if (! $tenantId) {
            return ['priorities' => collect()];
        }

        $priorities = collect();

        // 1. Setup blocked
        $blockedRuns = LocationInitialSetupSyncRun::query()
            ->where('tenant_id', $tenantId)
            ->where('status', 'blocked')
            ->where('created_at', '>=', now()->subDays(7))
            ->with('location')
            ->latest()
            ->limit(3)
            ->get();

        foreach ($blockedRuns as $run) {
            $priorities->push([
                'type' => 'setup_blocked',
                'title' => 'Setup blocked',
                'location_name' => $run->location?->name ?? 'Unknown',
                'reason' => 'Location setup sync is blocked. Check readiness.',
                'status' => 'Blocked',
                'status_color' => 'danger',
                'link' => $run->location ? "/dashboard/{$tenantId}/locations/{$run->location->uuid}" : null,
            ]);
        }

        // 2. Event posts in review queue
        $eventPosts = LocationSeoEventOpportunity::query()
            ->where('tenant_id', $tenantId)
            ->where('is_duplicate_canonical', true)
            ->whereNotIn('owner_action_v2', ['skip', 'historical'])
            ->whereHas('eventPostDraft', fn ($q) => $q->whereIn('metadata->applicability', ['good_fit', 'verify_first']))
            ->with('location')
            ->latest('updated_at')
            ->limit(3)
            ->get();

        foreach ($eventPosts as $post) {
            $priorities->push([
                'type' => 'event_post',
                'title' => $post->title ?: 'Event post draft',
                'location_name' => $post->location?->name ?? 'Unknown',
                'reason' => 'Event post draft needs review before publishing.',
                'status' => 'Review needed',
                'status_color' => 'warning',
                'link' => "/dashboard/{$tenantId}/location-seo-event-posts",
            ]);
        }

        // 3. SEO suggestions needing review
        $suggestions = LocationSeoSuggestion::query()
            ->where('tenant_id', $tenantId)
            ->where('status', 'suggested')
            ->whereNotIn('suggestion_type', ['profile_optimization'])
            ->whereNull('content_quality_flags')
            ->with('location')
            ->latest('created_at')
            ->limit(3)
            ->get();

        foreach ($suggestions as $s) {
            $priorities->push([
                'type' => 'seo_suggestion',
                'title' => $s->title ?: 'SEO suggestion',
                'location_name' => $s->location?->name ?? 'Unknown',
                'reason' => 'Local SEO suggestion ready for review.',
                'status' => 'Review needed',
                'status_color' => 'warning',
                'link' => "/dashboard/{$tenantId}/location-seo-suggestions",
            ]);
        }

        return ['priorities' => $priorities->take(10)];
    }
}
