<?php

namespace App\Services\Greplio\Marketing;

use App\Models\BlogPost;
use App\Models\MarketingContentPillar;
use App\Models\MarketingForbiddenClaim;
use App\Models\MarketingPost;
use App\Models\MarketingProductFact;
use App\Models\MarketingSetting;

/**
 * Builds the grounded reference packet handed to the generator.
 *
 * The packet contains ONLY platform-owned marketing inputs: approved product
 * facts, pillars, forbidden claims, the Greplio brand profile, admin-entered
 * ideas and recent Greplio marketing output. No customer tenant data.
 */
class MarketingReferenceData
{
    public function __construct(private readonly MarketingAntiRepetitionService $antiRepetition) {}

    /**
     * @return array{settings: MarketingSetting, facts: array<int, string>, forbidden: array<int, string>, pillars: array<int, array<string, mixed>>, recent: array<string, mixed>}
     */
    public function packet(
        ?string $pillarKey = null,
        ?MarketingPost $excludePost = null,
        ?BlogPost $excludeBlogPost = null,
    ): array {
        $settings = MarketingSetting::current();

        return [
            'settings' => $settings,
            'facts' => $this->facts(),
            'forbidden' => $this->forbiddenClaims(),
            'pillars' => $this->pillars(),
            'recent' => $this->antiRepetition->recentWindow($excludePost, $excludeBlogPost),
            'requested_pillar' => $pillarKey,
        ];
    }

    /**
     * @return array<int, string>
     */
    public function facts(): array
    {
        return MarketingProductFact::query()
            ->enabled()
            ->orderBy('id')
            ->pluck('fact')
            ->map(static fn ($fact): string => (string) $fact)
            ->all();
    }

    /**
     * @return array<int, string>
     */
    public function forbiddenClaims(): array
    {
        return MarketingForbiddenClaim::query()
            ->enabled()
            ->orderBy('id')
            ->pluck('claim')
            ->map(static fn ($claim): string => (string) $claim)
            ->all();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function pillars(): array
    {
        return MarketingContentPillar::query()
            ->enabled()
            ->orderBy('sort')
            ->get(['key', 'name', 'description', 'weight'])
            ->map(static fn (MarketingContentPillar $pillar): array => [
                'key' => $pillar->key,
                'name' => $pillar->name,
                'description' => $pillar->description,
                'weight' => $pillar->weight,
            ])
            ->all();
    }

    /**
     * @return array<int, string>
     */
    public function recentPostTitles(): array
    {
        return MarketingPost::query()
            ->orderByDesc('id')
            ->limit((int) config('services.greplio.marketing.recent_social_posts', 20))
            ->pluck('internal_title')
            ->map(static fn ($title): string => (string) $title)
            ->all();
    }
}
