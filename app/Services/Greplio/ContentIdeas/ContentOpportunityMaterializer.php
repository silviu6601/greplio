<?php

namespace App\Services\Greplio\ContentIdeas;

use App\Models\ContentIdea;
use App\Models\Location;
use App\Models\LocationBusinessPost;
use Illuminate\Support\Str;

/**
 * Step 29A — keep the active Content Ideas set small, fresh and honest.
 *
 * At most one "Post next" idea plus two "Good ideas" per location. A refreshed
 * analysis updates the same concept in place, retires stale ideas and never
 * resurrects a Used or Dismissed topic on its own.
 */
class ContentOpportunityMaterializer
{
    public function __construct(
        private readonly ContentIdeaRepetitionGuard $guard,
        private readonly ContentOpportunityHistory $history,
        private readonly ContentOpportunityEligibility $eligibility,
        private readonly ContentOpportunityPreparedStateResolver $prepared,
    ) {}

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    public function materialize(Location $location, ContentOpportunityResult $result, array $context = []): array
    {
        /*
         * A failed provider run never changes the customer's ideas: the job
         * keeps the last good set and the failure stays visible in logs.
         */
        if ($result->hasFailed()) {
            return ['materialized' => false, 'reason' => 'failed_run', 'active' => $this->activeCount($location)];
        }

        $ideas = $this->guard->dedupe($result->ideas);
        $history = $this->history->forLocation($location);
        $factsContext = (array) ($context['facts_context'] ?? ['facts' => []]);

        $accepted = [];
        $suppressionReasons = [];
        $preparedStates = [];

        foreach ($ideas as $idea) {
            $prepared = $this->prepared->resolveCandidate((int) $location->tenant_id, (int) $location->id, $idea);
            $preparedStates[(string) $idea['idea_key']] = $prepared;
            $verdict = $this->eligibility->evaluateCandidate(
                $location,
                $factsContext,
                $idea,
                $history,
                $prepared->isReadyForYou(),
            );

            if ($verdict['eligible']) {
                $accepted[] = $idea;

                continue;
            }

            $suppressionReasons[(string) $idea['idea_key']] = $this->suppressionReason($verdict);
        }

        $ideas = $accepted;

        $now = now();
        $created = $updated = $retired = $reopened = 0;
        $keptKeys = [];

        foreach (array_values($ideas) as $index => $idea) {
            $key = (string) $idea['idea_key'];
            $status = $index === 0 ? ContentIdea::STATUS_POST_NEXT : ContentIdea::STATUS_GOOD_IDEA;

            $existing = ContentIdea::query()
                ->where('tenant_id', $location->tenant_id)
                ->where('location_id', $location->id)
                ->where('idea_key', $key)
                ->first();

            /*
             * The human lifecycle wins: a used or dismissed concept stays used
             * or dismissed. Greplio may pick the same concept again only after
             * the customer reopens it.
             */
            if ($existing !== null && in_array($existing->status, [ContentIdea::STATUS_USED, ContentIdea::STATUS_DISMISSED], true)) {
                continue;
            }

            $attributes = [
                'status' => $status,
                'freshness' => $idea['freshness'],
                'title' => $idea['title'],
                'why_now' => $idea['why_now'],
                'content_angle' => $idea['content_angle'],
                'key_points' => $idea['key_points'],
                'suggested_visual' => $idea['suggested_visual'],
                'evidence_basis' => $idea['evidence_basis'],
                'prompt_version' => $context['prompt_version'] ?? ContentOpportunityFactsBuilder::PROMPT_VERSION,
                'context_fingerprint' => $context['context_fingerprint'] ?? null,
                'provider' => $context['provider'] ?? null,
                'model' => $context['model'] ?? null,
                'last_refreshed_at' => $now,
            ];

            /*
             * Step 34B — reconcile with real Google Posts work: when a usable
             * draft already exists for this opportunity, the link is recorded
             * so the customer is sent to that draft instead of a second one.
             */
            $prepared = $preparedStates[$key] ?? null;

            if ($prepared !== null && $prepared->isReadyForYou() && $prepared->post !== null) {
                $attributes['prepared_as_post_id'] = (int) $prepared->post->getKey();
            } elseif ($existing !== null && $existing->prepared_as_post_id !== null) {
                /*
                 * Step 34B — an active idea may not keep claiming prepared work
                 * that no longer resolves to a real, usable draft.
                 */
                $attributes['prepared_as_post_id'] = null;
            }

            if ($existing === null) {
                ContentIdea::query()->create($attributes + [
                    'tenant_id' => $location->tenant_id,
                    'location_id' => $location->id,
                    'idea_key' => $key,
                    'first_seen_at' => $now,
                ]);
                $created++;
            } else {
                if ($existing->status === ContentIdea::STATUS_RETIRED) {
                    $reopened++;
                }

                $existing->fill($attributes + ['retired_at' => null, 'retired_reason' => null])->save();
                $updated++;
            }

            $keptKeys[] = $key;
        }

        $retired = $this->retireStale($location, $keptKeys, $suppressionReasons);

        $readyForYou = $this->reconcilePreparedWork($location, $keptKeys, (string) ($context['context_fingerprint'] ?? ''));

        return [
            'materialized' => true,
            'created' => $created,
            'updated' => $updated,
            'reopened' => $reopened,
            'retired' => $retired,
            'active' => $this->activeCount($location),
            'suppressed' => $suppressionReasons,
            'ready_for_you' => $readyForYou,
        ];
    }

    /**
     * Replace the customer's own topic in place after the handoff, so the same
     * opportunity never appears as two unrelated tasks.
     */
    public function markPrepared(ContentIdea $idea, int $googlePostId): void
    {
        $idea->forceFill([
            'status' => ContentIdea::STATUS_USED,
            'prepared_as_post_id' => $googlePostId,
            'used_at' => now(),
        ])->save();

        /*
         * "Post next" always answers the customer's question: when the idea
         * they just used was the one Post next, the next good idea takes its
         * place instead of leaving the location without a suggestion.
         */
        $this->promoteNextIdea($idea);
    }

    /**
     * Keep exactly one Post next per location.
     *
     * Called whenever the current Post next leaves the active pool (used,
     * dismissed or demoted). The pool is replenished asynchronously afterwards;
     * this only promotes what is already there, and never invents an idea.
     */
    public function promoteNextIdea(ContentIdea $idea): ?ContentIdea
    {
        $hasPostNext = ContentIdea::query()
            ->where('tenant_id', $idea->tenant_id)
            ->where('location_id', $idea->location_id)
            ->where('status', ContentIdea::STATUS_POST_NEXT)
            ->exists();

        if ($hasPostNext) {
            return null;
        }

        $next = ContentIdea::query()
            ->where('tenant_id', $idea->tenant_id)
            ->where('location_id', $idea->location_id)
            ->where('status', ContentIdea::STATUS_GOOD_IDEA)
            ->whereKeyNot($idea->getKey())
            ->orderBy('id')
            ->first();

        $next?->forceFill(['status' => ContentIdea::STATUS_POST_NEXT])->save();

        return $next;
    }

    /**
     * @param  array<int, string>  $keptKeys
     */
    private function retireStale(Location $location, array $keptKeys, array $suppressionReasons = []): int
    {
        $rows = ContentIdea::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->whereIn('status', ContentIdea::ACTIVE_STATUSES)
            /*
             * Step 29E — a customer's own idea is never Greplio's to retire:
             * only Greplio suggestions are replaced when the pool refreshes.
             */
            ->where('origin', ContentIdea::ORIGIN_GREPLIO)
            ->when($keptKeys !== [], fn ($query) => $query->whereNotIn('idea_key', $keptKeys))
            ->get();

        $retired = 0;

        foreach ($rows as $row) {
            $reason = $suppressionReasons[(string) $row->idea_key]
                ?? ($keptKeys === [] ? 'no_supported_opportunity' : 'replaced_by_newer_opportunity');

            $attributes = [
                'status' => ContentIdea::STATUS_RETIRED,
                'retired_at' => now(),
                'retired_reason' => $reason,
            ];

            /*
             * Step 34B — a retired row must not keep claiming prepared work that
             * no longer resolves to a real, usable draft for this topic.
             */
            if ($row->prepared_as_post_id !== null && ! $this->prepared->resolve($row)->isReadyForYou()) {
                $attributes['prepared_as_post_id'] = null;
            }

            $row->forceFill($attributes)->save();

            $retired++;
        }

        return $retired;
    }

    /**
     * The exact deterministic reason an opportunity was withheld.
     *
     * @param  array<string, mixed>  $verdict
     */
    private function suppressionReason(array $verdict): string
    {
        $reasons = (array) ($verdict['reasons'] ?? []);

        if (in_array('repeat_of_existing_topic', $reasons, true)) {
            return 'repeat_of_existing_topic';
        }

        if (in_array('why_now_is_absence_of_content', $reasons, true)) {
            return 'why_now_was_not_a_reason';
        }

        if (in_array('no_supported_signal', $reasons, true) || in_array('weak_signal_only', $reasons, true)) {
            return 'no_supported_signal';
        }

        foreach (['no_evidence_references', 'no_business_specific_evidence', 'evidence_has_no_reference_detail'] as $reason) {
            if (in_array($reason, $reasons, true)) {
                return 'no_business_specific_evidence';
            }
        }

        return 'ineligible';
    }

    /**
     * Step 34B — an opportunity with real prepared work must not disappear.
     *
     * When a usable Google Post draft is already waiting for a human, the
     * topic's existing Greplio row is kept (or restored from retirement) and
     * linked to that draft, so the customer sees "READY FOR YOU" instead of a
     * duplicate "prepare a post" request.
     *
     * @param  array<int, string>  $keptKeys
     * @return array<int, array<string, mixed>>
     */
    private function reconcilePreparedWork(Location $location, array $keptKeys, string $fingerprint): array
    {
        $activeCount = $this->activeCount($location);
        $hasPostNext = ContentIdea::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->where('status', ContentIdea::STATUS_POST_NEXT)
            ->exists();

        $ready = [];

        $candidates = ContentIdea::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->where('origin', ContentIdea::ORIGIN_GREPLIO)
            ->whereIn('status', [ContentIdea::STATUS_GOOD_IDEA, ContentIdea::STATUS_RETIRED])
            ->orderByDesc('last_refreshed_at')
            ->orderByDesc('id')
            ->limit(10)
            ->get();

        foreach ($candidates as $idea) {
            if (in_array((string) $idea->idea_key, $keptKeys, true) || $activeCount >= 3) {
                continue;
            }

            $prepared = $this->prepared->resolve($idea);

            if (! $prepared->isReadyForYou() || $prepared->post === null) {
                continue;
            }

            /* Never show the same prepared draft as two opportunities. */
            if (ContentIdea::query()
                ->where('tenant_id', $location->tenant_id)
                ->where('location_id', $location->id)
                ->whereIn('status', ContentIdea::ACTIVE_STATUSES)
                ->where('prepared_as_post_id', (int) $prepared->post->getKey())
                ->exists()) {
                continue;
            }

            $status = $hasPostNext ? ContentIdea::STATUS_GOOD_IDEA : ContentIdea::STATUS_POST_NEXT;
            $hasPostNext = $hasPostNext || $status === ContentIdea::STATUS_POST_NEXT;

            $idea->forceFill([
                'status' => $status,
                'prepared_as_post_id' => (int) $prepared->post->getKey(),
                'retired_at' => null,
                'retired_reason' => null,
                'context_fingerprint' => $fingerprint !== '' ? $fingerprint : $idea->context_fingerprint,
                'last_refreshed_at' => now(),
            ])->save();

            $keptKeys[] = (string) $idea->idea_key;
            $activeCount++;

            $ready[] = [
                'idea_id' => (int) $idea->getKey(),
                'title' => (string) $idea->title,
                'status' => $status,
                'prepared_post_id' => (int) $prepared->post->getKey(),
                'reason' => 'usable_draft_already_waiting',
            ];
        }

        return $ready;
    }

    private function activeCount(Location $location): int
    {
        return ContentIdea::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->active()
            ->count();
    }

    /**
     * Topics Greplio already handled or published recently.
     *
     * @return array<int, string>
     */
    public function recentTopics(Location $location): array
    {
        $handled = ContentIdea::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->whereIn('status', [ContentIdea::STATUS_USED, ContentIdea::STATUS_DISMISSED])
            ->orderByDesc('updated_at')
            ->limit(20)
            ->get()
            ->map(fn (ContentIdea $idea): string => (string) $idea->title)
            ->all();

        $published = LocationBusinessPost::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->whereNotNull('post_text')
            ->orderByDesc('post_date')
            ->limit(6)
            ->pluck('post_text')
            ->map(fn (string $text): string => Str::limit(trim($text), 200, ''))
            ->all();

        return array_values(array_filter(array_merge($handled, $published), fn (string $topic): bool => trim($topic) !== ''));
    }
}
