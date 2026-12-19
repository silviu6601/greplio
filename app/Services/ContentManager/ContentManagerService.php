<?php

namespace App\Services\ContentManager;

use App\Models\BusinessContentItem;
use App\Models\BusinessGrowthPlan;
use App\Models\GrowthOpportunity;
use App\Models\Location;
use App\Models\User;
use App\Services\LocationAccessService;
use App\Services\ProfileOptimization\ProfileOpportunityService;
use App\Services\ProfileOptimization\ProfileValueFormatter;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use InvalidArgumentException;

class ContentManagerService
{
    private const DRAFTABLE = ['gbp_post', 'educational_post', 'website_article'];

    public function __construct(
        private readonly LocationAccessService $access,
        private readonly ProfileOpportunityService $opportunities,
        private readonly ProfileValueFormatter $formatter,
        private readonly ContentDrafter $drafter,
        private readonly ContentPolicyGuard $guard,
    ) {}

    /**
     * Ordered content topics from current growth opportunities and confirmed
     * profile services. No AI call is made here.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function topics(Location $location): Collection
    {
        $topics = collect();
        $snapshot = $this->opportunities->snapshot($location);

        $opportunities = GrowthOpportunity::query()
            ->where('location_id', $location->getKey())
            ->where('tenant_id', $location->tenant_id)
            ->whereNull('superseded_at')
            ->where('lifecycle_state', 'confirmed')
            ->whereIn('type', ['competitor_gap', 'unmeasured_offering', 'profile_improvement'])
            ->whereNotNull('offering')
            ->orderByRaw("CASE priority WHEN 'high' THEN 0 WHEN 'medium' THEN 1 ELSE 2 END")
            ->orderByDesc('score')
            ->get();

        foreach ($opportunities as $opportunity) {
            if ($topics->count() >= 5) {
                break;
            }

            $topic = $this->topicForOpportunity($opportunity);

            if ($topic === null) {
                continue;
            }

            $topics->push($topic);
        }

        $usedServices = $topics->pluck('related_service')->map(fn (string $service): string => mb_strtolower(trim($service)))->filter()->all();

        if ($topics->count() < 3 && $snapshot !== null) {
            foreach ((array) data_get($snapshot->normalized, 'service_items', []) as $item) {
                $service = $this->formatter->serviceName($item);

                if ($service === '' || in_array(mb_strtolower($service), $usedServices, true)) {
                    continue;
                }

                $topics->push([
                    'opportunity_id' => null,
                    'content_type' => 'educational_post',
                    'topic' => "What to expect with {$service}",
                    'purpose' => 'Help local customers understand a service the business genuinely provides.',
                    'related_service' => $service,
                    'audience' => 'Local customers deciding whether to contact this business',
                    'keyword_cluster' => [],
                    'demand_evidence' => '',
                    'priority' => 'medium',
                ]);
                $usedServices[] = mb_strtolower($service);
            }
        }

        return $topics->values();
    }

    public function generateDraft(Location $location, User $user, ?int $opportunityId = null): BusinessContentItem
    {
        $this->authorize($location, $user);
        $topic = $this->topics($location)->firstWhere('opportunity_id', $opportunityId)
            ?? ($opportunityId === null ? $this->topics($location)->first() : null);

        if ($topic === null) {
            throw new InvalidArgumentException('There is no suitable content topic for this business right now.');
        }

        $plan = $this->activePlan($location);
        $opportunity = $topic['opportunity_id'] === null
            ? null
            : GrowthOpportunity::query()->find($topic['opportunity_id']);
        $dedupeKey = $this->dedupeKey($location, (string) $topic['content_type'], (string) $topic['related_service'], (string) $topic['topic']);
        $existing = BusinessContentItem::query()->where('dedupe_key', $dedupeKey)->first();

        if ($existing instanceof BusinessContentItem && ! in_array($existing->status, ['cancelled', 'superseded', 'rejected'], true)) {
            return $existing;
        }

        if ($existing instanceof BusinessContentItem && $existing->status === 'rejected') {
            throw new InvalidArgumentException('You rejected this topic. Greplio will not draft it again until the evidence changes.');
        }

        $business = $this->businessContext($location);
        $history = $this->recentHistory($location);
        $result = $this->drafter->draftPost($business, [
            'topic' => (string) $topic['topic'],
            'purpose' => (string) $topic['purpose'],
            'audience' => (string) $topic['audience'],
            'related_service' => (string) $topic['related_service'],
            'keyword_cluster' => (array) ($topic['keyword_cluster'] ?? []),
            'demand_evidence' => (string) ($topic['demand_evidence'] ?? ''),
        ], $history);
        $draft = (array) $result['draft'];
        $errors = $this->guard->validatePost($draft, $business['allowed_claims']);

        if ($errors !== []) {
            throw new InvalidArgumentException('Greplio withheld a draft that contained unsupported claims: '.implode(' ', $errors));
        }

        $item = $this->persistDraft(
            $location,
            $user,
            $plan,
            $opportunity,
            (string) $topic['content_type'],
            (string) $topic['topic'],
            (string) ($topic['purpose'] ?? ''),
            (string) ($topic['related_service'] ?? ''),
            (array) ($topic['keyword_cluster'] ?? []),
            (array) $topic,
            $draft,
            $result,
            $dedupeKey,
        );

        return $item;
    }

    public function generateArticle(Location $location, User $user, string $topic, string $relatedService = ''): BusinessContentItem
    {
        $this->authorize($location, $user);

        if (trim($topic) === '') {
            throw new InvalidArgumentException('An article topic is required.');
        }

        $plan = $this->activePlan($location);
        $dedupeKey = $this->dedupeKey($location, 'website_article', $relatedService, $topic);
        $existing = BusinessContentItem::query()->where('dedupe_key', $dedupeKey)->first();

        if ($existing instanceof BusinessContentItem && ! in_array($existing->status, ['cancelled', 'superseded', 'rejected'], true)) {
            return $existing;
        }

        $business = $this->businessContext($location);
        $result = $this->drafter->draftWebsiteArticle($business, [
            'topic' => $topic,
            'purpose' => 'Answer a genuine customer question and help visitors choose the right service.',
            'related_service' => $relatedService,
            'audience' => 'Local customers researching this topic',
        ]);
        $draft = (array) $result['draft'];

        if (mb_strlen((string) ($draft['article'] ?? '')) < 400) {
            throw new InvalidArgumentException('The generated article was too short to be useful.');
        }

        return $this->persistDraft(
            $location,
            $user,
            $plan,
            null,
            'website_article',
            (string) ($draft['title'] ?? $topic),
            'Answer a genuine customer question and help visitors choose the right service.',
            $relatedService,
            [],
            ['topic' => $topic, 'related_service' => $relatedService],
            $draft,
            $result,
            $dedupeKey,
        );
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function prepareOffer(Location $location, User $user, array $input): BusinessContentItem
    {
        $this->authorize($location, $user);
        $errors = $this->guard->validateOffer($input);

        if ($errors !== []) {
            throw new InvalidArgumentException(implode(' ', $errors));
        }

        $draft = [
            'title' => $input['title'],
            'description' => $input['description'],
            'start_date' => $input['start_date'],
            'end_date' => $input['end_date'],
            'terms' => $input['terms'] ?? '',
            'redemption' => $input['redemption'] ?? '',
            'url' => $input['url'] ?? null,
        ];

        return $this->persistOwnerContent(
            $location,
            $user,
            'offer',
            (string) $input['title'],
            (string) ($input['purpose'] ?? 'Give customers an accurate, time-limited reason to choose this business.'),
            $draft,
            $this->dedupeKey($location, 'offer', '', (string) $input['title']),
        );
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function prepareEvent(Location $location, User $user, array $input): BusinessContentItem
    {
        $this->authorize($location, $user);
        $errors = $this->guard->validateEvent($input);

        if ($errors !== []) {
            throw new InvalidArgumentException(implode(' ', $errors));
        }

        $draft = [
            'title' => $input['title'],
            'description' => $input['description'],
            'start_at' => $input['start_at'],
            'end_at' => $input['end_at'],
            'timezone' => $input['timezone'],
            'location' => $input['location'] ?? null,
            'registration' => $input['registration'] ?? null,
            'url' => $input['url'] ?? null,
        ];

        return $this->persistOwnerContent(
            $location,
            $user,
            'event',
            (string) $input['title'],
            (string) ($input['purpose'] ?? 'Tell customers about a real upcoming business event.'),
            $draft,
            $this->dedupeKey($location, 'event', '', (string) $input['title']),
        );
    }

    public function requestPhoto(Location $location, User $user, string $request, int $contentId): BusinessContentItem
    {
        $this->authorize($location, $user);
        $content = BusinessContentItem::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->getKey())
            ->findOrFail($contentId);

        if (trim($request) === '') {
            throw new InvalidArgumentException('Describe the photo that would help.');
        }

        $content->forceFill([
            'media_request' => ['request' => trim($request), 'requested_at' => now()->toIso8601String()],
            'status' => 'needs_media',
        ])->save();

        return $content;
    }

    public function approve(Location $location, User $user, int $contentId): BusinessContentItem
    {
        $this->authorize($location, $user);
        $content = $this->ownedItem($location, $contentId);

        if (! in_array($content->status, ['draft', 'ready_for_review', 'awaiting_approval'], true)) {
            return $content;
        }

        if (! filled($content->content_hash) || ! filled($content->draft)) {
            throw new InvalidArgumentException('This content is not ready to approve.');
        }

        $content->forceFill([
            'status' => 'approved',
            'approved_content_hash' => $content->content_hash,
            'approved_by' => $user->getKey(),
            'approved_at' => now(),
        ])->save();

        return $content;
    }

    public function reject(Location $location, User $user, int $contentId): BusinessContentItem
    {
        $this->authorize($location, $user);
        $content = $this->ownedItem($location, $contentId);

        if (! in_array($content->status, ['draft', 'ready_for_review', 'awaiting_approval', 'approved', 'scheduled'], true)) {
            return $content;
        }

        $content->forceFill([
            'status' => 'rejected',
            'approved_by' => null,
            'approved_at' => null,
            'approved_content_hash' => null,
            'scheduled_for' => null,
        ])->save();

        return $content;
    }

    public function defer(Location $location, User $user, int $contentId): BusinessContentItem
    {
        $this->authorize($location, $user);
        $content = $this->ownedItem($location, $contentId);
        $content->forceFill(['status' => 'deferred'])->save();

        return $content;
    }

    public function cancel(Location $location, User $user, int $contentId): BusinessContentItem
    {
        $this->authorize($location, $user);
        $content = $this->ownedItem($location, $contentId);
        $content->forceFill(['status' => 'cancelled', 'scheduled_for' => null])->save();

        return $content;
    }

    public function schedule(Location $location, User $user, int $contentId, string $scheduledFor): BusinessContentItem
    {
        $this->authorize($location, $user);
        $content = $this->ownedItem($location, $contentId);

        if ($content->status !== 'approved' || ! filled($content->approved_content_hash)) {
            throw new InvalidArgumentException('Only approved content can be scheduled.');
        }

        $time = strtotime($scheduledFor);

        if ($time === false || $time <= time()) {
            throw new InvalidArgumentException('Choose a future publication time.');
        }

        $content->forceFill(['status' => 'scheduled', 'scheduled_for' => now()->setTimestamp($time)])->save();

        return $content;
    }

    /**
     * Provider payload preparation only. The configured bundle.social client
     * does not currently expose local-post publishing, so this never claims an
     * external publication happened.
     *
     * @return array<string, mixed>
     */
    public function dryRunPayload(BusinessContentItem $content): array
    {
        if ($content->status !== 'approved' && $content->status !== 'scheduled') {
            throw new InvalidArgumentException('Only approved content can be prepared for publication.');
        }

        return [
            'destination' => $content->destination,
            'external_publishing_supported' => false,
            'external_publishing_disabled' => true,
            'reason' => 'The configured Google Business Profile provider does not expose local-post publishing in this release.',
            'prepared_payload' => [
                'content_type' => $content->content_type,
                'title' => $content->title,
                'body' => $content->body,
                'call_to_action' => $content->call_to_action,
                'cta_url' => $content->cta_url,
                'scheduled_for' => $content->scheduled_for?->toIso8601String(),
            ],
            'verification_status' => 'unverified',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function businessContext(Location $location): array
    {
        $snapshot = $this->opportunities->snapshot($location);
        $services = collect((array) ($snapshot?->normalized['service_items'] ?? []))
            ->map(fn (mixed $item): string => $this->formatter->serviceName($item))
            ->filter()
            ->unique()
            ->values()
            ->implode(', ');

        return [
            'business_name' => (string) ($snapshot?->normalized['business_name'] ?? $location->name),
            'category' => (string) data_get($snapshot?->normalized, 'primary_category.displayName', ''),
            'city' => (string) data_get($snapshot?->normalized, 'address.locality', ''),
            'services' => $services,
            'language' => data_get($snapshot?->normalized, 'address.regionCode') === 'RO' ? 'Romanian' : 'American English',
            'allowed_claims' => [],
        ];
    }

    /**
     * @param  array<string, mixed>  $draft
     * @param  array<string, mixed>  $result
     * @param  array<string, mixed>  $evidence
     */
    private function persistDraft(
        Location $location,
        User $user,
        ?BusinessGrowthPlan $plan,
        ?GrowthOpportunity $opportunity,
        string $contentType,
        string $title,
        string $purpose,
        string $relatedService,
        array $keywordCluster,
        array $evidence,
        array $draft,
        array $result,
        string $dedupeKey,
    ): BusinessContentItem {
        $body = $contentType === 'website_article'
            ? (string) ($draft['article'] ?? '')
            : (string) ($draft['body'] ?? '');
        $hash = hash('sha256', json_encode([
            'content_type' => $contentType,
            'title' => $contentType === 'website_article' ? ($draft['title'] ?? $title) : $title,
            'headline' => $draft['headline'] ?? null,
            'body' => $body,
            'call_to_action' => $draft['call_to_action'] ?? null,
        ], JSON_UNESCAPED_UNICODE));

        return BusinessContentItem::query()->create([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->getKey(),
            'business_growth_plan_id' => $plan?->getKey(),
            'growth_opportunity_id' => $opportunity?->getKey(),
            'source_opportunity_version' => $opportunity?->snapshot_id,
            'source_evidence_fingerprint' => $opportunity?->evidence_fingerprint,
            'content_type' => $contentType,
            'status' => 'awaiting_approval',
            'proposal_version' => 1,
            'content_hash' => $hash,
            'title' => $contentType === 'website_article' ? (string) ($draft['title'] ?? $title) : $title,
            'summary' => $contentType === 'website_article' ? (string) ($draft['summary'] ?? '') : (string) ($draft['headline'] ?? ''),
            'purpose' => $purpose,
            'customer_intent' => (string) ($evidence['audience'] ?? ''),
            'related_service' => $relatedService,
            'keyword_cluster' => $keywordCluster,
            'evidence' => [
                ...$evidence,
                'model' => $result['model'] ?? null,
                'prompt_version' => $result['prompt_version'] ?? null,
                'effective_prompt' => $result['effective_prompt'] ?? null,
                'input_tokens' => $result['input_tokens'] ?? null,
                'output_tokens' => $result['output_tokens'] ?? null,
                'cost_usd' => $result['cost_usd'] ?? null,
            ],
            'draft' => $draft,
            'body' => $body,
            'call_to_action' => (string) ($draft['call_to_action'] ?? ''),
            'cta_url' => null,
            'destination' => $contentType === 'website_article' ? 'website' : 'google_business_profile',
            'dedupe_key' => $dedupeKey,
            'retention_expires_at' => now()->addDays(max(1, (int) config('services.profile_optimization.provider_content_retention_days', 30))),
        ]);
    }

    /**
     * @param  array<string, mixed>  $draft
     */
    private function persistOwnerContent(Location $location, User $user, string $contentType, string $title, string $purpose, array $draft, string $dedupeKey): BusinessContentItem
    {
        $existing = BusinessContentItem::query()->where('dedupe_key', $dedupeKey)->first();

        if ($existing instanceof BusinessContentItem && ! in_array($existing->status, ['cancelled', 'superseded'], true)) {
            throw new InvalidArgumentException('This content item already exists.');
        }

        $body = (string) ($draft['description'] ?? '');
        $hash = hash('sha256', json_encode($draft, JSON_UNESCAPED_UNICODE));

        return BusinessContentItem::query()->create([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->getKey(),
            'business_growth_plan_id' => $this->activePlan($location)?->getKey(),
            'content_type' => $contentType,
            'status' => 'awaiting_approval',
            'proposal_version' => 1,
            'content_hash' => $hash,
            'title' => $title,
            'purpose' => $purpose,
            'draft' => $draft,
            'body' => $body,
            'destination' => 'google_business_profile',
            'dedupe_key' => $dedupeKey,
            'retention_expires_at' => now()->addDays(max(1, (int) config('services.profile_optimization.provider_content_retention_days', 30))),
        ]);
    }

    private function topicForOpportunity(GrowthOpportunity $opportunity): ?array
    {
        $service = trim((string) $opportunity->offering);

        if ($service === '') {
            return null;
        }

        $cluster = (array) $opportunity->keyword_cluster;
        $demand = '';

        if (isset($cluster['average_search_volume']) && is_numeric($cluster['average_search_volume'])) {
            $demand = "About {$cluster['average_search_volume']} searches per month for {$service}.";
        }

        return [
            'opportunity_id' => $opportunity->getKey(),
            'content_type' => 'gbp_post',
            'topic' => "Why customers choose this business for {$service}",
            'purpose' => 'Turn a measured local growth opportunity into useful customer-facing information.',
            'related_service' => $service,
            'audience' => 'Local customers comparing providers for this service',
            'keyword_cluster' => $cluster,
            'demand_evidence' => $demand,
            'priority' => $opportunity->priority,
        ];
    }

    private function activePlan(Location $location): ?BusinessGrowthPlan
    {
        return $location->businessGrowthPlans()->where('status', 'active')->latest('version')->first();
    }

    private function ownedItem(Location $location, int $contentId): BusinessContentItem
    {
        return BusinessContentItem::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->getKey())
            ->findOrFail($contentId);
    }

    private function dedupeKey(Location $location, string $contentType, string $relatedService, string $topic): string
    {
        return hash('sha256', $location->getKey().'|'.$contentType.'|'.Str::slug($relatedService).'|'.Str::slug($topic));
    }

    /**
     * @return array<int, string>
     */
    private function recentHistory(Location $location): array
    {
        return BusinessContentItem::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->getKey())
            ->whereIn('content_type', ['gbp_post', 'educational_post'])
            ->whereIn('status', ['approved', 'scheduled', 'submitted', 'published', 'verified'])
            ->latest('id')
            ->limit(6)
            ->get()
            ->map(fn (BusinessContentItem $item): string => "{$item->title}: {$item->summary}")
            ->all();
    }

    private function authorize(Location $location, User $user): void
    {
        if (! $this->access->canManage($user, $location)) {
            throw new AuthorizationException;
        }
    }
}
