<?php

namespace App\Services\ReviewManager;

use App\Models\BusinessReview;
use App\Models\Location;
use App\Services\BusinessTwin\BusinessIntelligenceContext;
use App\Services\Prospects\ReviewThemeService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

class ReviewCenterService
{
    public function __construct(
        private readonly ReviewThemeService $themes,
        private readonly BusinessIntelligenceContext $intelligence,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function overview(Location $location): array
    {
        $reviews = $location->businessReviews()->orderByDesc('review_created_at')->get();

        return [
            'total_imported' => $reviews->count(),
            'official_rating' => null,
            'official_review_count' => null,
            'new_reviews' => $reviews->where('review_created_at', '>=', now()->subDays(30))->count(),
            'unanswered' => $reviews->where('reply_status', 'unanswered')->count(),
            'needs_attention' => $reviews->where('attention_required', true)->count(),
            'awaiting_approval' => $reviews->where('reply_status', 'awaiting_approval')->count(),
            'verified_replies' => $reviews->where('reply_status', 'verified')->count(),
            'answered' => $reviews->whereIn('reply_status', ['answered', 'submitted', 'verified'])->count(),
            'failed_sync' => $reviews->where('reply_status', 'failed')->count(),
        ];
    }

    /**
     * @return Collection<int, BusinessReview>
     */
    public function inbox(Location $location): Collection
    {
        return $location->businessReviews()
            ->whereNull('deleted_at')
            ->orderByRaw("CASE reply_status WHEN 'requires_information' THEN 0 WHEN 'awaiting_approval' THEN 1 WHEN 'unanswered' THEN 2 WHEN 'failed' THEN 3 WHEN 'answered' THEN 4 ELSE 5 END")
            ->orderByDesc('review_created_at')
            ->limit(100)
            ->get();
    }

    /**
     * @return array<string, mixed>
     */
    public function themes(Location $location, bool $analyze = false): array
    {
        $rows = $location->businessReviews()
            ->whereNotNull('text')
            ->orderByDesc('review_created_at')
            ->limit(50)
            ->get()
            ->map(fn (BusinessReview $review, int $index): array => [
                'id' => 'r'.($index + 1),
                'rating' => $review->rating,
                'date' => $review->review_created_at?->toDateString(),
                'text' => (string) $review->text,
            ])
            ->all();

        // Analysis is a paid AI call: opening a screen only reads what an owner asked for earlier.
        $key = 'review-themes:'.$location->getKey().':'.ReviewThemeService::PROMPT_VERSION.':'.hash('sha256', (string) json_encode($rows));
        $stored = Cache::get($key);

        $owner = $this->intelligence->ownerProjection($location);

        if ($stored !== null || ! $analyze) {
            return $stored !== null ? $this->withoutDeclined($stored, $owner['declined_services'])
                : ['themes' => [], 'status' => $rows === [] ? 'no_review_text' : 'not_analyzed'];
        }

        $result = $this->themes->analyze($rows, (string) $owner['primary_category']);

        if (($result['status'] ?? null) === 'available') {
            Cache::put($key, $result, now()->addDays(90));
        }

        return $this->withoutDeclined($result, $owner['declined_services']);
    }

    /**
     * What customers wrote stays as it is; advice about a service the owner does not offer is left
     * out, also from an analysis stored before the answer.
     *
     * @param  array<string, mixed>  $result
     * @param  array<int, string>  $declined
     * @return array<string, mixed>
     */
    private function withoutDeclined(array $result, array $declined): array
    {
        if (isset($result['recommendations'])) {
            $result['recommendations'] = array_values(array_filter((array) $result['recommendations'],
                fn (array $row): bool => ! $this->intelligence->mentionsAny(($row['action'] ?? '').' '.($row['theme'] ?? ''), $declined)));
        }

        return $result;
    }
}
