<?php

namespace App\Services\Greplio\ContentIdeas;

use App\Models\ContentIdea;
use Illuminate\Support\Str;

/**
 * Step 29A — the normalized content opportunity set for one location.
 *
 * The engine returns at most one POST_NEXT idea plus a couple of GOOD_IDEA
 * ideas. The AI never decides status wording or technical identity; this value
 * object enforces the bounded vocabulary and a stable idea key.
 */
class ContentOpportunityResult
{
    public const STATUS_OK = 'ok';

    public const STATUS_FAILED = 'failed';

    public const PRIORITY_POST_NEXT = 'POST_NEXT';

    public const PRIORITY_GOOD_IDEA = 'GOOD_IDEA';

    /** One best idea plus at most two additional ideas. */
    public const MAX_IDEAS = 3;

    /**
     * @param  array<int, array<string, mixed>>  $ideas
     * @param  array<string, mixed>  $meta
     */
    public function __construct(
        public readonly array $ideas,
        public readonly string $status,
        public readonly array $meta = [],
        public readonly ?string $failureReason = null,
    ) {}

    public function hasFailed(): bool
    {
        return $this->status === self::STATUS_FAILED;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $meta
     */
    public static function fromStructured(array $payload, array $meta): self
    {
        $raw = $payload['ideas'] ?? [];
        $ideas = [];
        $seen = [];
        $postNextUsed = false;

        if (is_array($raw)) {
            foreach ($raw as $candidate) {
                if (! is_array($candidate)) {
                    continue;
                }

                $idea = self::normalizeIdea($candidate, $postNextUsed);

                if ($idea === null) {
                    continue;
                }

                if (isset($seen[$idea['idea_key']])) {
                    continue;
                }

                $seen[$idea['idea_key']] = true;

                if ($idea['status'] === ContentIdea::STATUS_POST_NEXT) {
                    $postNextUsed = true;
                }

                $ideas[] = $idea;

                if (count($ideas) >= self::MAX_IDEAS) {
                    break;
                }
            }
        }

        /*
         * Nothing survives the vocabulary/variety rules: that is a valid
         * answer ("no strong idea") and must never be padded with filler.
         */
        return new self($ideas, self::STATUS_OK, $meta);
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    public static function failed(string $reason, array $meta = []): self
    {
        return new self([], self::STATUS_FAILED, $meta, $reason);
    }

    /**
     * @param  array<string, mixed>  $candidate
     * @return array<string, mixed>|null
     */
    private static function normalizeIdea(array $candidate, bool $postNextUsed): ?array
    {
        $title = trim((string) ($candidate['title'] ?? ''));
        $whyNow = trim((string) ($candidate['why_now'] ?? ''));
        $angle = trim((string) ($candidate['content_angle'] ?? ''));

        if ($title === '' || $whyNow === '' || $angle === '') {
            return null;
        }

        $keyPoints = [];

        foreach ((array) ($candidate['key_points'] ?? []) as $point) {
            $point = trim((string) $point);

            if ($point !== '') {
                $keyPoints[] = Str::limit($point, 220, '');
            }
        }

        $keyPoints = array_values(array_unique($keyPoints));

        if (count($keyPoints) < 2) {
            return null;
        }

        $keyPoints = array_slice($keyPoints, 0, 4);

        $freshness = (string) ($candidate['freshness'] ?? '');
        $freshness = in_array($freshness, [ContentIdea::FRESHNESS_TIME_SENSITIVE, ContentIdea::FRESHNESS_EVERGREEN], true)
            ? $freshness
            : ContentIdea::FRESHNESS_EVERGREEN;

        $priority = strtoupper((string) ($candidate['priority'] ?? ''));
        $status = ($priority === self::PRIORITY_POST_NEXT && ! $postNextUsed)
            ? ContentIdea::STATUS_POST_NEXT
            : ContentIdea::STATUS_GOOD_IDEA;

        if ($priority === self::PRIORITY_POST_NEXT && $postNextUsed) {
            /* Only one idea can be "post next"; the rest become good ideas. */
            $status = ContentIdea::STATUS_GOOD_IDEA;
        }

        $evidence = [];

        foreach ((array) ($candidate['evidence_basis'] ?? []) as $item) {
            if (is_array($item)) {
                $label = trim((string) ($item['label'] ?? ''));
                $detail = trim((string) ($item['detail'] ?? ''));

                if ($label !== '') {
                    $evidence[] = array_filter(['label' => $label, 'detail' => $detail !== '' ? Str::limit($detail, 200, '') : null]);

                    continue;
                }
            }

            $label = trim((string) $item);

            if ($label !== '') {
                $evidence[] = ['label' => Str::limit($label, 120, '')];
            }
        }

        if ($evidence === []) {
            return null;
        }

        return [
            'idea_key' => self::ideaKey($candidate, $title),
            'status' => $status,
            'freshness' => $freshness,
            'title' => Str::limit($title, 160, ''),
            'why_now' => Str::limit($whyNow, 600, ''),
            'content_angle' => Str::limit($angle, 600, ''),
            'key_points' => $keyPoints,
            'suggested_visual' => ($visual = trim((string) ($candidate['suggested_visual'] ?? ''))) !== ''
                ? Str::limit($visual, 300, '')
                : null,
            'evidence_basis' => array_slice($evidence, 0, 5),
        ];
    }

    /**
     * A stable semantic identity: prefer the model's key, otherwise derive it
     * from the title so a refreshed response updates the same row.
     *
     * @param  array<string, mixed>  $candidate
     */
    private static function ideaKey(array $candidate, string $title): string
    {
        $key = Str::slug(Str::limit((string) ($candidate['idea_key'] ?? ''), 60, ''));

        return $key !== '' ? $key : Str::slug(Str::limit($title, 60, ''));
    }
}
