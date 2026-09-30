<?php

namespace App\Services\Greplio\Marketing;

use App\Constants\MarketingPlatform;
use App\Constants\MarketingPostVariantStatus;
use App\Models\MarketingPost;
use App\Models\MarketingPostVariant;

/**
 * Turns the generated core idea + per-platform copy into one canonical
 * MarketingPostVariant per platform, including the bundle.social `data`
 * payload for that platform (see bundle.social platform parameters).
 */
class MarketingPlatformVariantBuilder
{
    public function __construct(private readonly MarketingUtmBuilder $utm) {}

    /**
     * @param  array<string, array<string, mixed>>  $variants  keyed by MarketingPlatform value
     */
    public function sync(MarketingPost $post, array $variants, ?string $imageAltText = null): void
    {
        $targets = $post->targetPlatformValues();

        foreach ($targets as $platformValue) {
            $platform = MarketingPlatform::tryFrom($platformValue);
            if ($platform === null) {
                continue;
            }

            $copy = $variants[$platformValue] ?? $variants[$platform->bundlePlatform()] ?? [];
            $text = $this->limit((string) ($copy['text'] ?? $post->core_copy ?? ''), $platform->textLimit());

            MarketingPostVariant::query()->updateOrCreate(
                ['marketing_post_id' => $post->getKey(), 'platform' => $platformValue],
                [
                    'title' => $this->nullableString($copy['title'] ?? null),
                    'text' => $text,
                    'description' => $this->nullableString($copy['description'] ?? null),
                    'first_comment' => $this->nullableString($copy['first_comment'] ?? null),
                    'payload_json' => $this->payloadFor($post, $platform, $copy, $imageAltText),
                    'status' => MarketingPostVariantStatus::READY->value,
                    'error' => null,
                ],
            );
        }

        // Drop variants for platforms no longer targeted while the post is
        // still local (never touch variants that already have a remote id).
        MarketingPostVariant::query()
            ->where('marketing_post_id', $post->getKey())
            ->whereNotIn('platform', $targets)
            ->whereNull('remote_post_id')
            ->delete();
    }

    /**
     * @param  array<string, mixed>  $copy
     * @return array<string, mixed>
     */
    public function payloadFor(MarketingPost $post, MarketingPlatform $platform, array $copy, ?string $imageAltText = null): array
    {
        $text = (string) ($copy['text'] ?? $post->core_copy ?? '');
        $ctaUrl = $this->nullableString($post->cta_url) ?? $this->nullableString($copy['url'] ?? null);
        $trackedUrl = $ctaUrl !== null ? $this->utm->forPlatform($ctaUrl, $platform, $post) : null;

        return match ($platform) {
            MarketingPlatform::LINKEDIN => array_filter([
                'text' => $text,
                'link' => $trackedUrl,
            ], static fn ($value): bool => $value !== null),
            MarketingPlatform::FACEBOOK, MarketingPlatform::INSTAGRAM => [
                'type' => 'POST',
                'text' => $text,
            ],
            MarketingPlatform::PINTEREST => array_filter([
                'text' => (string) ($copy['title'] ?? $post->internal_title),
                'description' => $text,
                'link' => $trackedUrl,
            ], static fn ($value): bool => filled($value)),
            MarketingPlatform::GOOGLE_BUSINESS => array_filter([
                'topicType' => 'STANDARD',
                'text' => $text,
                'callToActionType' => $trackedUrl !== null ? 'LEARN_MORE' : null,
                'callToActionUrl' => $trackedUrl,
            ], static fn ($value): bool => $value !== null),
            MarketingPlatform::REDDIT => [
                // A subreddit must be chosen manually; proactive Reddit
                // promotion is intentionally not automated.
                'text' => (string) ($copy['title'] ?? $post->internal_title),
            ],
            default => [
                'text' => $text,
            ],
        };
    }

    private function limit(string $text, int $limit): string
    {
        if (mb_strlen($text) <= $limit) {
            return $text;
        }

        return rtrim(mb_substr($text, 0, max(1, $limit - 1))).'…';
    }

    private function nullableString(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
