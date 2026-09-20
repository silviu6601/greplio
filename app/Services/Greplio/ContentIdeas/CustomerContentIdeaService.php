<?php

namespace App\Services\Greplio\ContentIdeas;

use App\Models\ContentIdea;
use App\Models\Location;
use Illuminate\Support\Str;

/**
 * Step 29E — the customer's own Content Idea.
 *
 * The text the customer typed is authoritative: Greplio stores it as
 * CUSTOMER_PROVIDED context, keeps it usable immediately (no AI required) and
 * never lets the automatic strategist retire it.
 */
class CustomerContentIdeaService
{
    public function __construct(
        private readonly ContentIdeaRepetitionGuard $guard,
    ) {}

    public function create(Location $location, string $topic, ?string $notes = null): ContentIdea
    {
        $topic = trim($topic);
        $notes = filled($notes) ? trim((string) $notes) : null;
        $now = now();

        return ContentIdea::query()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'idea_key' => $this->uniqueIdeaKey($location, $topic),
            'origin' => ContentIdea::ORIGIN_CUSTOMER,
            'customer_notes' => $notes,
            /*
             * The customer's own idea never displaces Greplio's "Post next".
             * It becomes "Post next" only when the location has none, so the
             * page keeps answering "what should I post next?".
             */
            'status' => $this->hasPostNext($location)
                ? ContentIdea::STATUS_GOOD_IDEA
                : ContentIdea::STATUS_POST_NEXT,
            'freshness' => ContentIdea::FRESHNESS_EVERGREEN,
            'title' => Str::limit($topic, 160, ''),
            /*
             * No Greplio strategy text is invented for a customer idea: the
             * customer's notes live in their own field, and the strategy
             * sections stay hidden until something honest fills them.
             */
            'why_now' => null,
            'content_angle' => null,
            'key_points' => null,
            'suggested_visual' => null,
            'evidence_basis' => [['label' => __('Your idea')]],
            'prompt_version' => null,
            'context_fingerprint' => null,
            'first_seen_at' => $now,
            'last_refreshed_at' => $now,
        ]);
    }

    /**
     * Edit before the idea has produced a draft: the customer still owns it.
     */
    public function update(ContentIdea $idea, string $topic, ?string $notes, ?Location $location = null): ContentIdea
    {
        $topic = trim($topic);
        $notes = filled($notes) ? trim((string) $notes) : null;

        $idea->forceFill([
            'location_id' => $location?->id ?? $idea->location_id,
            'title' => Str::limit($topic, 160, ''),
            'why_now' => null,
            'customer_notes' => $notes,
            'last_refreshed_at' => now(),
        ])->save();

        return $idea;
    }

    /**
     * Deterministic similarity only: no paid AI call while saving.
     */
    public function similarActiveIdea(Location $location, string $topic, ?int $ignoreIdeaId = null): ?ContentIdea
    {
        $topic = trim($topic);

        if ($topic === '') {
            return null;
        }

        return ContentIdea::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->active()
            ->when($ignoreIdeaId !== null, fn ($query) => $query->whereKeyNot($ignoreIdeaId))
            ->orderBy('id')
            ->get()
            ->first(fn (ContentIdea $existing): bool => $this->guard->isRepeat($topic, [(string) $existing->title]));
    }

    private function hasPostNext(Location $location): bool
    {
        return ContentIdea::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->where('status', ContentIdea::STATUS_POST_NEXT)
            ->exists();
    }

    private function uniqueIdeaKey(Location $location, string $topic): string
    {
        $base = Str::slug(Str::limit($topic, 60, '')) ?: 'your-idea';
        $key = $base;
        $suffix = 2;

        while (ContentIdea::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->where('idea_key', $key)
            ->exists()
        ) {
            $key = $base.'-'.$suffix;
            $suffix++;
        }

        return $key;
    }
}
