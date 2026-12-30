<?php

namespace App\Services\ReviewManager;

use App\Models\BusinessContentItem;
use App\Models\Location;
use App\Models\User;
use App\Services\BusinessTwin\BusinessIntelligenceContext;
use App\Services\ContentManager\ContentManagerService;
use Illuminate\Support\Collection;

class ReviewContentService
{
    public function __construct(
        private readonly ReviewCenterService $center,
        private readonly ContentManagerService $content,
    ) {}

    /**
     * Anonymized review themes become useful, factual content topics without
     * promoting an unconfirmed service or exposing a reviewer.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function suggestions(Location $location): Collection
    {
        $analysis = $this->center->themes($location);
        $topics = collect();
        $intelligence = app(BusinessIntelligenceContext::class);
        $declined = $intelligence->declinedServices($location);

        foreach ((array) ($analysis['themes'] ?? []) as $theme) {
            $label = trim((string) ($theme['theme'] ?? ''));

            if ($label === '' || $topics->count() >= 5 || $intelligence->mentionsAny($label, $declined)) {
                continue;
            }

            $sentiment = (string) ($theme['sentiment'] ?? '');
            $topics->push([
                'key' => 'review_theme_'.hash('sha256', $sentiment.'|'.$label),
                'topic' => $sentiment === 'complaint'
                    ? "What to expect with {$label}"
                    : "How we take care of {$label}",
                'purpose' => $sentiment === 'complaint'
                    ? 'Help customers set accurate expectations from a recurring review theme.'
                    : 'Build trust from a customer experience customers repeatedly mention.',
                'related_service' => '',
                'source_evidence' => 'Review theme: '.$label.' ('.($theme['mentions'] ?? 0).' anonymized review mentions)',
            ]);
        }

        return $topics->values();
    }

    public function generate(Location $location, User $user, string $key): BusinessContentItem
    {
        $suggestion = $this->suggestions($location)->firstWhere('key', $key);

        if ($suggestion === null) {
            throw new \InvalidArgumentException('This review-driven topic is no longer available.');
        }

        return $this->content->generateReviewDrivenDraft(
            $location,
            $user,
            (string) $suggestion['topic'],
            (string) $suggestion['purpose'],
            (string) $suggestion['related_service'],
            (string) $suggestion['source_evidence'],
        );
    }
}
