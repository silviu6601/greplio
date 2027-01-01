<?php

namespace App\Services;

use App\Filament\Dashboard\Pages\ContentManager;
use App\Filament\Dashboard\Pages\Location\Categories;
use App\Filament\Dashboard\Pages\Location\GrowthOpportunities;
use App\Filament\Dashboard\Pages\Location\Services;
use App\Filament\Dashboard\Pages\ProfileGuard;
use App\Filament\Dashboard\Pages\ProfileOptimization;
use App\Filament\Dashboard\Pages\ReviewCenter;
use App\Models\Location;
use App\Services\BusinessManager\ServiceIdentity;
use App\Services\BusinessTwin\BusinessRecommendations;
use App\Services\BusinessTwin\ServiceInventoryService;
use App\Services\ContinuousIntelligence\ContinuousIntelligenceService;
use App\Services\ProfileOptimization\ProfileQuestionService;
use App\Services\Prospects\GrowthOpportunityEngine;
use Illuminate\Support\Carbon;

/** What is really waiting on the owner for one business, from data already stored. */
class OwnerAttention
{
    public function __construct(
        private readonly ContinuousIntelligenceService $intelligence,
        private readonly ProfileQuestionService $questions,
        private readonly LocationAccessService $access,
    ) {}

    /**
     * Read once per request: the header and Home ask for the same list.
     *
     * @return array<int, array{count: int, text: string, url: string}>
     */
    public function items(Location $location): array
    {
        $key = 'greplio.attention.'.$location->id.'.'.auth()->id();
        if (! request()->attributes->has($key)) {
            request()->attributes->set($key, $this->read($location));
        }

        return request()->attributes->get($key);
    }

    /** @return array<int, array{count: int, text: string, url: string}> */
    private function read(Location $location): array
    {
        // Someone who can only look has nothing to decide.
        if (! $this->access->canManage(auth()->user(), $location)) {
            return [];
        }

        $id = ['location' => $location->id];
        $questionRows = $this->questions->questions($location);
        $questionAreas = $questionRows->pluck('area')->all();
        $topicHasQuestion = fn (string $topic): bool => match ($topic) {
            'attributes' => in_array('attributes', $questionAreas, true) || in_array('accessibility', $questionAreas, true),
            'booking' => in_array('links', $questionAreas, true),
            default => in_array(BusinessRecommendations::TOPICS[$topic][1] ?? null, $questionAreas, true),
        };
        $profileTopics = app(BusinessRecommendations::class)->open($location)
            ->reject(fn (array $row): bool => in_array($row['topic'] ?? null, ['services', 'categories'], true))
            ->reject(fn (array $row): bool => $topicHasQuestion((string) ($row['topic'] ?? '')))
            ->count();
        $open = $this->intelligence->open($location);
        $openById = $open->keyBy('id');
        $asks = $this->intelligence->statuses($location, $open)
            ->filter(fn (array $status, int $opportunityId): bool => in_array($status['state'], ['needs_confirmation', 'prepared'], true)
                && $openById->get($opportunityId)?->type !== GrowthOpportunityEngine::TYPE_UNCONFIRMED_SERVICE)
            ->count() + $profileTopics;
        $openServiceRows = $open->filter(fn ($opportunity): bool => $opportunity->type === GrowthOpportunityEngine::TYPE_UNCONFIRMED_SERVICE
            && data_get($opportunity->evidence, 'source') !== 'category'
            && in_array($opportunity->lifecycle_state, ['detected', 'new'], true))->values();
        $openServiceOfferings = $openServiceRows->map(fn ($opportunity): string => ServiceIdentity::canonical((string) $opportunity->offering))->all();
        $serviceDecisions = $openServiceRows->count()
            + app(ServiceInventoryService::class)->cataloguePendingCount($location, $openServiceOfferings);
        $categoryDecisions = $open->filter(fn ($opportunity): bool => $opportunity->type === GrowthOpportunityEngine::TYPE_UNCONFIRMED_SERVICE
            && data_get($opportunity->evidence, 'source') === 'category'
            && in_array($opportunity->lifecycle_state, ['detected', 'new'], true))->count();
        $reviews = $location->businessReviews()->whereIn('reply_status', ['awaiting_approval', 'unanswered'])
            ->selectRaw('reply_status, count(*) as total')->groupBy('reply_status')->pluck('total', 'reply_status');
        $items = [
            [$this->openGuardFindings($location), ':count profile protection finding needs review|:count profile protection findings need review', ProfileGuard::class],
            [$serviceDecisions, ':count service needs your confirmation|:count services need your confirmation', Services::class],
            [$categoryDecisions, ':count category needs your confirmation|:count categories need your confirmation', Categories::class],
            [$asks, ':count recommendation needs your answer|:count recommendations need your answer', GrowthOpportunities::class],
            [$location->businessActions()->where('status', 'awaiting_approval')->count(), ':count profile change needs your approval|:count profile changes need your approval', ProfileOptimization::class],
            [$questionRows->count(), ':count short question about your business|:count short questions about your business', ProfileOptimization::class],
            [$location->businessContentItems()->where('status', 'awaiting_approval')->count(), ':count post needs your approval|:count posts need your approval', ContentManager::class],
            [(int) $reviews->get('awaiting_approval', 0), ':count reply is ready for your approval|:count replies are ready for your approval', ReviewCenter::class],
            [(int) $reviews->get('unanswered', 0), ':count review has no reply|:count reviews have no reply', ReviewCenter::class],
        ];

        return array_values(array_map(
            fn (array $item): array => ['count' => $item[0], 'text' => trans_choice($item[1], $item[0]), 'url' => $item[2]::getUrl($id)],
            array_filter($items, fn (array $item): bool => $item[0] > 0),
        ));
    }

    /** Findings of the newest protection check that were not resolved, dismissed or still snoozed. */
    private function openGuardFindings(Location $location): int
    {
        $scan = $location->profileGuardScans()->latest()->first();

        return collect((array) $scan?->findings)->filter(function (array $finding) use ($scan): bool {
            $resolution = $scan->resolutions[$finding['type'] ?? ''] ?? null;

            return $resolution === null
                || (($resolution['status'] ?? null) === 'snoozed' && Carbon::parse($resolution['until'])->isPast());
        })->count();
    }
}
