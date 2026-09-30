<?php

namespace App\Jobs\Greplio;

use App\Constants\MarketingPlatform;
use App\Constants\MarketingPostStatus;
use App\Models\MarketingAnalyticsSnapshot;
use App\Models\MarketingPost;
use App\Services\Greplio\BundleSocial\BundleSocialPostClient;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Bounded analytics sync for recent published marketing posts.
 *
 * bundle.social deletes analytics after 30 days, so this refreshes only a
 * small recent window and never force-refreshes aggressively (rate limits).
 */
class SyncMarketingAnalyticsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public const WINDOWS = [
        '24h' => 1,
        '3d' => 3,
        '7d' => 7,
        '30d' => 30,
    ];

    public int $tries = 1;

    public function __construct(public int $limit = 25) {}

    public function handle(BundleSocialPostClient $client): void
    {
        if (blank(config('services.bundle_social.api_key'))) {
            return;
        }

        $posts = MarketingPost::query()
            ->where('status', MarketingPostStatus::PUBLISHED->value)
            ->whereNotNull('bundle_post_id')
            ->where('published_at', '>=', now()->subDays(30))
            ->orderByDesc('published_at')
            ->limit(max(1, $this->limit))
            ->get();

        foreach ($posts as $post) {
            try {
                $this->syncPost($post, $client);
            } catch (Throwable $exception) {
                Log::warning('greplio.marketing.analytics_sync_failed', [
                    'marketing_post_uuid' => $post->uuid,
                    'reason' => mb_substr($exception->getMessage(), 0, 160),
                ]);
            }
        }
    }

    private function syncPost(MarketingPost $post, BundleSocialPostClient $client): void
    {
        $ageInDays = $post->published_at !== null
            ? (int) floor(Carbon::parse((string) $post->published_at)->diffInDays(now()))
            : 0;

        $applicable = array_filter(self::WINDOWS, static fn (int $days): bool => $ageInDays >= $days || $days === 1);

        $missing = MarketingAnalyticsSnapshot::query()
            ->where('marketing_post_id', $post->getKey())
            ->pluck('window')
            ->all();

        $toCapture = array_diff(array_keys($applicable), $missing);

        if ($toCapture === []) {
            return;
        }

        foreach ($post->variants()->get() as $variant) {
            $platform = MarketingPlatform::fromBundle($variant->platform);

            if ($platform === null) {
                continue;
            }

            $response = $client->getPostAnalytics((string) $post->bundle_post_id, $platform->bundlePlatform());
            $metrics = $this->metricsFrom($response, $platform);

            foreach ($toCapture as $window) {
                MarketingAnalyticsSnapshot::query()->updateOrCreate(
                    [
                        'marketing_post_id' => $post->getKey(),
                        'platform' => $platform->value,
                        'window' => $window,
                    ],
                    [
                        'metrics' => $metrics,
                        'captured_at' => Carbon::now(),
                    ],
                );
            }
        }
    }

    /**
     * @param  array<string, mixed>  $response
     * @return array<string, int|float>
     */
    private function metricsFrom(array $response, MarketingPlatform $platform): array
    {
        $metrics = data_get($response, 'analytics.'.$platform->bundlePlatform())
            ?? data_get($response, 'analytics')
            ?? data_get($response, 'data')
            ?? [];

        if (! is_array($metrics)) {
            return [];
        }

        $allowed = ['views', 'impressions', 'likes', 'comments', 'shares', 'reach', 'saves', 'clicks'];
        $normalized = [];

        foreach ($allowed as $key) {
            $value = data_get($metrics, $key);

            if (is_numeric($value)) {
                $normalized[$key] = $value + 0;
            }
        }

        return $normalized;
    }
}
