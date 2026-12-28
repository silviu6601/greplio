<?php

namespace App\Services\ContinuousIntelligence;

use App\Models\ProspectReport;

/**
 * Deterministic competitor observations for isolated QA records. Nothing is fetched or bought,
 * every value is marked simulated, and each round changes so that comparison can be exercised.
 */
class SimulatedEvidenceProvider implements EvidenceProvider
{
    public function __construct(private readonly CompetitorProfiles $profiles) {}

    public function collect(ProspectReport $report, array $item, array $observation): array
    {
        $id = $item['place_id'] ?? null;
        if (! isset($observation['competitors'][$id])) {
            return $observation;
        }
        $profile = $observation['competitors'][$id];
        $round = (int) ($profile['sources'][$item['kind'] === 'competitor_posts' ? 'posts' : 'services']['round'] ?? 0) + 1;

        if ($item['kind'] === 'competitor_listing') {
            $trade = mb_strtolower((string) ($profile['categories'][0] ?? 'local business'));
            $services = ["Sample {$trade} consultation", 'Sample same-day visits', ...($round > 1 ? ['Sample weekend appointments'] : [])];
            $day = ['09:00-17:00', ...array_fill(0, 4, '09:00-17:00'), $round > 1 ? '10:00-16:00' : '10:00-14:00', 'closed'];
            $profile = $this->profiles->record($profile, 'services', $services, 'simulated');
            $profile = $this->profiles->record($profile, 'products', ['Sample gift card'], 'simulated');
            $profile = $this->profiles->record($profile, 'hours', array_combine(['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'], $day), 'simulated');
            $profile['sources']['services']['round'] = $round;
        }
        if ($item['kind'] === 'competitor_posts') {
            $profile = $this->profiles->record($profile, 'posts', ['count' => $round, 'latest_at' => now()->toIso8601String()], 'simulated');
            $profile['sources']['posts']['round'] = $round;
        }
        $observation['competitors'][$id] = $profile;

        return $observation;
    }
}
