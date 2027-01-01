<?php

namespace App\Services\ContentManager;

use App\Models\BusinessContentItem;
use App\Models\BusinessGrowthPlan;
use App\Models\GrowthOpportunity;
use App\Models\GrowthOpportunityDecision;
use App\Models\Location;
use App\Models\User;
use App\Services\BusinessManager\ServiceIdentity;
use App\Services\BusinessTwin\BusinessIntelligenceContext;
use App\Services\BusinessTwin\BusinessMarketResolver;
use App\Services\LocationAccessService;
use App\Services\ProfileOptimization\ProfileOpportunityService;
use App\Services\ProfileOptimization\ProfileValueFormatter;
use App\Services\Prospects\GrowthOpportunityEngine;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Arr;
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
        private readonly PhotoRequestService $photoRequests,
        private readonly ContentTopicSelector $topics,
    ) {}

    /**
     * Ordered content topics from current growth opportunities and confirmed
     * profile services. No AI call is made here.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function topics(Location $location): Collection
    {
        return $this->topics
            ->candidates($location)
            ->take(5)
            ->map(fn (array $topic): array => $this->attachDraftStatus($location, $topic))
            ->values();
    }

    /**
     * @param  array<string, mixed>  $topic
     * @return array<string, mixed>
     */
    private function attachDraftStatus(Location $location, array $topic): array
    {
        $existing = BusinessContentItem::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->getKey())
            ->whereIn('content_type', ['gbp_post', 'educational_post'])
            ->when(filled($topic['related_service']), fn ($query) => $query->where('related_service', $topic['related_service']))
            ->whereNotIn('status', ['cancelled', 'superseded', 'rejected'])
            ->latest('id')
            ->first();

        $topic['has_draft'] = $existing instanceof BusinessContentItem;
        $topic['existing_item_id'] = $existing?->getKey();

        return $topic;
    }

    public function generateDraft(Location $location, User $user, ?int $opportunityId = null): BusinessContentItem
    {
        $this->authorize($location, $user);
        $existing = BusinessContentItem::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->getKey())
            ->whereIn('content_type', ['gbp_post', 'educational_post'])
            ->when($opportunityId !== null, fn ($query) => $query->where('growth_opportunity_id', $opportunityId))
            ->whereNotIn('status', ['cancelled', 'superseded', 'rejected'])
            ->latest('id')
            ->first();
        if ($existing instanceof BusinessContentItem) {
            return $existing;
        }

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
        $errors = [...$this->guard->validatePost(
            $draft,
            $business['allowed_claims'],
            $business['confirmed_services'],
            $business['unconfirmed_services'],
            $business['contact_channels'],
        ), ...$this->declinedMentions($draft, $business)];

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

    /**
     * Prepare a draft from a topic already selected by the deterministic weekly
     * scheduler. The generation run owns eligibility, authorization and the
     * location/week idempotency boundary.
     *
     * @param  array<string, mixed>  $topic
     */
    public function generateAutomaticDraft(Location $location, array $topic): BusinessContentItem
    {
        $title = (string) ($topic['topic'] ?? '');
        $service = (string) ($topic['related_service'] ?? '');

        if ($title === '' || $service === '') {
            throw new InvalidArgumentException('A confirmed service and content topic are required.');
        }

        $dedupeKey = hash('sha256', $this->dedupeKey(
            $location,
            (string) ($topic['content_type'] ?? 'gbp_post'),
            $service,
            $title,
        ).'|weekly-period|'.(string) ($topic['generation_period'] ?? '').'|attempt|'.(int) ($topic['generation_attempt'] ?? 1));
        $existing = BusinessContentItem::query()->where('dedupe_key', $dedupeKey)->first();

        if ($existing instanceof BusinessContentItem && ! in_array($existing->status, ['cancelled', 'superseded'], true)) {
            return $existing;
        }

        $business = $this->businessContext($location);
        $result = $this->drafter->draftPost($business, [
            'topic' => $title,
            'purpose' => (string) ($topic['purpose'] ?? ''),
            'audience' => (string) ($topic['audience'] ?? 'Local customers'),
            'related_service' => $service,
            'keyword_cluster' => (array) ($topic['keyword_cluster'] ?? []),
            'demand_evidence' => (string) ($topic['demand_evidence'] ?? ''),
        ], $this->recentHistory($location));
        $draft = (array) $result['draft'];
        $errors = [
            ...$this->guard->validatePost(
                $draft,
                $business['allowed_claims'],
                $business['confirmed_services'],
                $business['unconfirmed_services'],
                $business['contact_channels'],
            ),
            ...$this->declinedMentions($draft, $business),
        ];

        if ($errors !== []) {
            throw new InvalidArgumentException('Greplio withheld a draft that contained unsupported claims: '.implode(' ', $errors));
        }

        return $this->persistDraft(
            $location,
            null,
            $this->activePlan($location),
            $topic['opportunity_id'] === null ? null : GrowthOpportunity::query()->find($topic['opportunity_id']),
            'gbp_post',
            $title,
            (string) ($topic['purpose'] ?? ''),
            $service,
            (array) ($topic['keyword_cluster'] ?? []),
            [
                ...$topic,
                'prepared_reason' => (string) ($topic['customer_reason'] ?? ''),
                'prepared_by' => 'weekly_automatic_draft',
            ],
            $draft,
            $result,
            $dedupeKey,
        );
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

        $errors = [...$this->guard->validateArticle($draft, $business['allowed_claims']), ...$this->declinedMentions($draft, $business)];

        if ($errors !== []) {
            throw new InvalidArgumentException('Greplio withheld an article that contained unsupported claims: '.implode(' ', $errors));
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

    public function generateReviewDrivenDraft(
        Location $location,
        User $user,
        string $topic,
        string $purpose,
        string $relatedService = '',
        string $sourceEvidence = '',
    ): BusinessContentItem {
        $this->authorize($location, $user);

        if (trim($topic) === '') {
            throw new InvalidArgumentException('A content topic is required.');
        }

        $dedupeKey = $this->dedupeKey($location, 'educational_post', $relatedService, $topic);
        $existing = BusinessContentItem::query()->where('dedupe_key', $dedupeKey)->first();

        if ($existing instanceof BusinessContentItem && ! in_array($existing->status, ['cancelled', 'superseded', 'rejected'], true)) {
            return $existing;
        }

        $business = $this->businessContext($location);
        $result = $this->drafter->draftPost($business, [
            'topic' => $topic,
            'purpose' => $purpose,
            'audience' => 'Local customers researching this topic',
            'related_service' => $relatedService,
            'keyword_cluster' => [],
            'demand_evidence' => $sourceEvidence,
        ], $this->recentHistory($location));
        $draft = (array) $result['draft'];
        $errors = [...$this->guard->validatePost(
            $draft,
            $business['allowed_claims'],
            $business['confirmed_services'],
            $business['unconfirmed_services'],
            $business['contact_channels'],
        ), ...$this->declinedMentions($draft, $business)];

        if ($errors !== []) {
            throw new InvalidArgumentException('Greplio withheld a draft that contained unsupported claims: '.implode(' ', $errors));
        }

        return $this->persistDraft(
            $location,
            $user,
            $this->activePlan($location),
            null,
            'educational_post',
            $topic,
            $purpose,
            $relatedService,
            [],
            ['topic' => $topic, 'purpose' => $purpose, 'audience' => 'Local customers researching this topic', 'related_service' => $relatedService, 'source_evidence' => $sourceEvidence],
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

        $photoRequest = $this->photoRequests->createRequest($location, $user, $request, $contentId);

        $content->forceFill([
            'media_request' => [
                'request' => trim($request),
                'requested_at' => now()->toIso8601String(),
                'photo_request_id' => $photoRequest->getKey(),
                'photo_request_uuid' => $photoRequest->uuid,
                'upload_url' => route('photo.upload', ['photo' => $photoRequest->uuid]),
                'expires_at' => $photoRequest->expires_at?->toIso8601String(),
            ],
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

        if (! filled($content->draft) || ! filled($content->body)) {
            throw new InvalidArgumentException('This content is not ready to approve.');
        }

        $this->assertNoDeclinedWork($location, (array) $content->draft);
        $content->forceFill(['content_hash' => $this->publicationHash($content)])->save();

        $content->forceFill([
            'status' => 'approved',
            'approved_content_hash' => $this->publicationHash($content),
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

        if ($content->status !== 'approved') {
            throw new InvalidArgumentException('Only approved content can be scheduled.');
        }

        if (! hash_equals((string) $content->approved_content_hash, $this->publicationHash($content))) {
            throw new InvalidArgumentException('This content changed after approval. Please review it again before scheduling.');
        }

        $this->assertNoDeclinedWork($location, (array) $content->draft);
        $time = strtotime($scheduledFor);

        if ($time === false || $time <= time()) {
            throw new InvalidArgumentException('Choose a future publication time.');
        }

        $content->forceFill(['status' => 'scheduled', 'scheduled_for' => now()->setTimestamp($time)])->save();

        return $content;
    }

    /**
     * Edit a generated draft. Material edits invalidate any existing approval
     * and bump the proposal version so a fresh review is always required.
     *
     * @param  array<string, mixed>  $draft
     */
    public function updateDraft(Location $location, User $user, int $contentId, array $draft): BusinessContentItem
    {
        $this->authorize($location, $user);
        $content = $this->ownedItem($location, $contentId);

        if (! in_array($content->status, ['draft', 'ready_for_review', 'awaiting_approval', 'approved', 'scheduled'], true)) {
            throw new InvalidArgumentException('This content can no longer be edited.');
        }

        $draft = [
            ...(array) $content->draft,
            ...array_intersect_key($draft, array_flip(['headline', 'body', 'call_to_action', 'call_to_action_type', 'call_to_action_url', 'summary', 'title', 'outline', 'article'])),
        ];
        $body = $content->content_type === 'website_article'
            ? (string) ($draft['article'] ?? '')
            : (string) ($draft['body'] ?? '');

        if ($content->content_type === 'website_article') {
            $errors = $this->guard->validateArticle($draft, []);
        } else {
            $business = $this->businessContext($location);
            $errors = $this->guard->validatePost(
                $draft,
                [],
                $business['confirmed_services'],
                $business['unconfirmed_services'],
                $business['contact_channels'],
            );
        }
        $this->assertNoDeclinedWork($location, $draft);

        if ($errors !== []) {
            throw new InvalidArgumentException(implode(' ', $errors));
        }

        $content->forceFill([
            'draft' => $draft,
            'body' => $body,
            'title' => $content->content_type === 'website_article' ? (string) ($draft['title'] ?? $content->title) : $content->title,
            'summary' => $content->content_type === 'website_article' ? (string) ($draft['summary'] ?? $content->summary) : (string) ($draft['headline'] ?? $content->summary),
            'call_to_action' => (string) ($draft['call_to_action'] ?? $content->call_to_action),
            'cta_type' => isset($draft['call_to_action_type']) ? mb_strtoupper((string) $draft['call_to_action_type']) : $content->cta_type,
            'cta_url' => $draft['call_to_action_url'] ?? $content->cta_url,
            'content_hash' => hash('sha256', json_encode($draft, JSON_UNESCAPED_UNICODE)),
            'proposal_version' => $content->proposal_version + 1,
            'status' => 'awaiting_approval',
            'approved_content_hash' => null,
            'approved_by' => null,
            'approved_at' => null,
            'scheduled_for' => null,
        ])->save();

        return $content;
    }

    public function reschedule(Location $location, User $user, int $contentId, string $scheduledFor): BusinessContentItem
    {
        $this->authorize($location, $user);
        $content = $this->ownedItem($location, $contentId);

        if ($content->status !== 'scheduled') {
            throw new InvalidArgumentException('Only scheduled content can be rescheduled.');
        }

        $time = strtotime($scheduledFor);

        if ($time === false || $time <= time()) {
            throw new InvalidArgumentException('Choose a future publication time.');
        }

        $content->forceFill(['scheduled_for' => now()->setTimestamp($time)])->save();

        return $content;
    }

    public function publicationHash(BusinessContentItem $content): string
    {
        return hash('sha256', json_encode([
            'content_type' => $content->content_type,
            'title' => $content->title,
            'summary' => $content->summary,
            'body' => $content->body,
            'call_to_action' => $content->call_to_action,
            'cta_type' => $content->cta_type,
            'cta_url' => $content->cta_url,
            'draft' => $content->draft,
            'destination' => $content->destination,
            'media_request' => $content->media_request,
        ], JSON_UNESCAPED_UNICODE));
    }

    /**
     * Provider payload preparation. The bundle.social post adapter exists, but
     * real external publication remains disabled until an authorized
     * destination is explicitly approved.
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
            'external_publishing_supported' => true,
            'external_publishing_disabled' => true,
            'reason' => 'Real external publication is disabled until an authorized test or customer destination is explicitly approved.',
            'prepared_payload' => [
                'content_type' => $content->content_type,
                'title' => $content->title,
                'body' => $content->body,
                'call_to_action' => $content->call_to_action,
                'cta_type' => $content->cta_type,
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
        $context = app(BusinessIntelligenceContext::class)->build($location);
        $owner = app(BusinessIntelligenceContext::class)->ownerProjection($location, $context);
        $market = app(BusinessMarketResolver::class)->resolve($location);
        $languageCode = (string) ($market['language'] ?? 'en');
        $language = class_exists(\Locale::class)
            ? \Locale::getDisplayLanguage($languageCode, 'en')
            : strtoupper($languageCode);
        if (($market['country_code'] ?? null) === 'US' && $languageCode === 'en') {
            $language = 'American English';
        }
        $services = collect((array) $owner['offered_services'])
            ->filter(fn (mixed $service): bool => is_string($service) && trim($service) !== '')
            ->unique(fn (string $service): string => ServiceIdentity::canonical($service))
            ->values();
        $website = is_array($context['website'] ?? null) ? $context['website'] : null;
        $products = array_values(array_filter(
            (array) data_get($context, 'operations.products_owner_supplied', []),
            fn (mixed $fact): bool => filled($fact),
        ));
        $verifiedFacts = array_values(array_filter([
            $products !== [] ? 'Confirmed products: '.implode(', ', $products) : null,
            $website !== null && filled($website['url'] ?? null) ? 'Observed website: '.$website['url'] : null,
            $website !== null && ! empty($website['services_mentioned'])
                ? 'Website mentions (untrusted unless also confirmed): '.implode(', ', (array) $website['services_mentioned'])
                : null,
            ! empty($context['operations']['regular_hours'])
                ? 'Profile hours: '.json_encode($context['operations']['regular_hours'], JSON_UNESCAPED_UNICODE)
                : null,
        ], fn (mixed $fact): bool => filled($fact)));
        $contact = (array) ($context['contact'] ?? []);
        $channels = array_values(array_filter([
            filled($contact['phone'] ?? null) ? 'phone' : null,
            filled($contact['website'] ?? null) ? 'website' : null,
            ! empty($contact['booking_links']) || filled($contact['public_booking_link'] ?? null) ? 'booking' : null,
        ], fn (mixed $channel): bool => filled($channel)));
        if ($channels === []) {
            $verifiedFacts[] = 'No verified phone, website or online booking channel is available. Do not tell customers to call, visit a website or book online.';
        }

        return [
            'business_name' => (string) (data_get($context, 'identity.name') ?: $location->name),
            'category' => (string) (data_get($context, 'categories.primary') ?: data_get($context, 'categories.canonical.primary.localized_label') ?: ''),
            'city' => (string) (data_get($market, 'locality') ?: data_get($context, 'business_information.address.locality') ?: ''),
            'services' => $services->implode(', '),
            'language' => $language ?: strtoupper($languageCode),
            'allowed_claims' => [],
            'verified_facts' => $verifiedFacts,
            'confirmed_services' => $services->all(),
            'declined_services' => (array) $owner['declined_services'],
            'unconfirmed_services' => (array) data_get($context, 'services.unconfirmed_candidates', []),
            'market' => $market,
            'category_identity' => data_get($context, 'categories.canonical', []),
            'confirmed_products' => $products,
            'website' => $website,
            'contact_channels' => $channels,
            'context_fingerprint' => $context['fingerprint'] ?? null,
        ];
    }

    /** @param  array<string, mixed>  $draft */
    private function assertNoDeclinedWork(Location $location, array $draft): void
    {
        $errors = $this->declinedMentions($draft, ['declined_services' => app(BusinessIntelligenceContext::class)->declinedServices($location)]);

        if ($errors !== []) {
            throw new InvalidArgumentException(implode(' ', $errors));
        }
    }

    /**
     * @param  array<string, mixed>  $draft
     * @param  array<string, mixed>  $business
     * @return array<int, string>
     */
    private function declinedMentions(array $draft, array $business): array
    {
        $text = implode("\n", array_filter(Arr::flatten($draft), 'is_string'));

        return app(BusinessIntelligenceContext::class)->mentionsAny($text, $business['declined_services'])
            ? ['It named a service you told me you do not offer.'] : [];
    }

    /**
     * @param  array<string, mixed>  $draft
     * @param  array<string, mixed>  $result
     * @param  array<string, mixed>  $evidence
     */
    private function persistDraft(
        Location $location,
        ?User $user,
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
            'call_to_action_type' => $draft['call_to_action_type'] ?? null,
            'call_to_action_url' => $draft['call_to_action_url'] ?? null,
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
                'provider' => $result['provider'] ?? null,
                'model' => $result['model'] ?? null,
                'prompt_version' => $result['prompt_version'] ?? null,
                'effective_prompt' => $result['effective_prompt'] ?? null,
                'input_tokens' => $result['input_tokens'] ?? null,
                'output_tokens' => $result['output_tokens'] ?? null,
                'cost_usd' => $result['cost_usd'] ?? null,
                'duration_ms' => $result['duration_ms'] ?? null,
                'provider_request_id' => $result['provider_request_id'] ?? null,
                'business_evidence' => $result['business_evidence'] ?? null,
            ],
            'draft' => $draft,
            'body' => $body,
            'call_to_action' => (string) ($draft['call_to_action'] ?? ''),
            'cta_type' => isset($draft['call_to_action_type']) ? mb_strtoupper((string) $draft['call_to_action_type']) : null,
            'cta_url' => $draft['call_to_action_url'] ?? null,
            'destination' => $contentType === 'website_article' ? 'website' : 'google_business_profile',
            'provider_request_id' => $result['provider_request_id'] ?? null,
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

    private function topicForOpportunity(GrowthOpportunity $opportunity, Location $location): ?array
    {
        $service = trim((string) $opportunity->offering);

        if ($service === '') {
            return null;
        }

        if (! $this->contentEligible($opportunity, $location)) {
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

    private function contentEligible(GrowthOpportunity $opportunity, Location $location): bool
    {
        if ($opportunity->type === GrowthOpportunityEngine::TYPE_UNCONFIRMED_SERVICE
            && $opportunity->lifecycle_state !== 'confirmed') {
            return false;
        }

        if ($this->serviceDeclined($location, (string) $opportunity->offering)) {
            return false;
        }

        $snapshot = $this->opportunities->snapshot($location);
        $services = collect((array) data_get($snapshot?->normalized, 'service_items', []))
            ->map(fn (mixed $item): string => mb_strtolower($this->formatter->serviceName($item)))
            ->filter()
            ->all();

        if ($services !== []
            && $opportunity->lifecycle_state !== 'confirmed'
            && ! in_array(mb_strtolower(trim((string) $opportunity->offering)), $services, true)) {
            return false;
        }

        return true;
    }

    private function serviceDeclined(Location $location, string $service): bool
    {
        $decision = GrowthOpportunityDecision::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->getKey())
            ->where('subject_type', 'service')
            ->whereNull('superseded_at')
            ->whereRaw('LOWER(subject_key) = ?', [mb_strtolower(trim($service))])
            ->latest('decided_at')
            ->first();

        return $decision !== null && $decision->declinesService();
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
            ->whereNotIn('status', ['cancelled', 'superseded'])
            ->latest('id')
            ->limit(8)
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
