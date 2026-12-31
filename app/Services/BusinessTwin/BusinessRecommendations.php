<?php

namespace App\Services\BusinessTwin;

use App\Filament\Dashboard\Pages\Location\BusinessProfile;
use App\Filament\Dashboard\Pages\Location\Categories;
use App\Filament\Dashboard\Pages\Location\PhotosMedia;
use App\Filament\Dashboard\Pages\Location\Services;
use App\Filament\Dashboard\Pages\ReviewCenter;
use App\Models\GrowthOpportunity;
use App\Models\Location;
use App\Models\User;
use App\Services\LocationAccessService;
use App\Services\ProfileOptimization\ProfileOpportunityService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * What the business analysis recommends, kept with one stable identity per subject so
 * the owner's decision survives the next daily run. Code decides which subjects apply;
 * the analysis only words and explains them.
 */
class BusinessRecommendations
{
    public const TYPE = 'profile_analysis';

    /** Subject => [priority, profile area it can be changed in, what the owner is asked for]. */
    public const TOPICS = [
        'services' => ['high', 'services', 'information'],
        'opening_hours' => ['high', 'regular_hours', 'confirmation'],
        'phone' => ['high', 'phone', 'information'],
        'website' => ['medium', 'website', 'confirmation'],
        'description' => ['high', 'description', 'information'],
        'photos' => ['high', 'photos', 'photo'],
        'booking' => ['medium', 'links', 'information'],
        'review_replies' => ['high', null, 'approval'],
        'reviews' => ['medium', null, 'none'],
        'categories' => ['medium', 'primary_category', 'confirmation'],
        'attributes' => ['low', 'attributes', 'confirmation'],
    ];

    private const DECIDED = ['rejected', 'deferred'];

    /** Deterministic wording used when the AI assessment has not produced a topic yet. */
    public const DETERMINISTIC = [
        'services' => ['Add the services you offer', 'Customers can only find you for what your profile says you offer. Tell me your services and I will keep the profile accurate.'],
        'opening_hours' => ['Confirm your opening hours', 'Missing or wrong hours can turn customers away. Confirm them once and I will keep them current.'],
        'phone' => ['Check your phone number', 'A working phone number lets customers reach you. Check that the number on your profile is correct.'],
        'website' => ['Review your website link', 'A correct website link sends customers to the real business. Check that the address is yours.'],
        'description' => ['Add a description', 'A short description tells customers what makes your business useful before they call or visit.'],
        'photos' => ['Add photos', 'Photos show customers the real business and help them choose you. Add a few recent, honest photos.'],
        'booking' => ['Add a booking link', 'A booking link turns interest into an appointment. Add the link customers should use.'],
        'review_replies' => ['Reply to recent reviews', 'A personal reply shows customers you are listening. I can prepare drafts for you to approve.'],
        'reviews' => ['Keep collecting honest reviews', 'Customers compare reviews before choosing. Ask every real customer for an honest review.'],
        'categories' => ['Add relevant categories', 'Categories decide which searches can show your business. Add only categories that describe it.'],
        'attributes' => ['Complete your business attributes', 'Attributes such as accessibility or payment options help customers know what to expect.'],
    ];

    public function __construct(
        private readonly BusinessIntelligenceContext $context,
        private readonly LocationAccessService $access,
    ) {}

    /**
     * The subjects the stored evidence supports right now.
     *
     * @param  ?array<string, mixed>  $context
     * @return array<int, string>
     */
    public function supported(Location $location, ?array $context = null): array
    {
        $context ??= $this->context->build($location);
        $conflicts = array_column($context['source_discrepancies'], 'field');
        $weekend = array_intersect(array_keys($context['operations']['regular_hours']), ['saturday', 'sunday']) !== [];
        $applies = [
            'services' => $context['services']['configured'] === [],
            'opening_hours' => $context['operations']['regular_hours'] === [] || $weekend || in_array('opening_hours', $conflicts, true),
            'phone' => blank($context['contact']['phone']) || in_array('phone', $conflicts, true),
            // A linked website may still be wrong for this business, so it may always be questioned.
            'website' => true,
            'description' => blank($context['business_information']['description']),
            'photos' => ($context['media']['owner_uploaded_count'] ?? 0) < 3,
            'booking' => $context['contact']['booking_links'] === [],
            'review_replies' => $context['reputation']['connected_reviews_unanswered'] + $context['reputation']['reply_drafts_waiting'] > 0,
            'reviews' => true,
            'categories' => $context['categories']['additional'] === [] || in_array('primary_category', $conflicts, true),
            'attributes' => $context['attributes']['available_for_category_count'] > 0,
        ];

        return array_values(array_keys(array_filter($applies)));
    }

    /**
     * Builds the profile recommendations that are already supported by stored business facts,
     * without any AI or growth-provider dependency. Existing AI or decided records are left
     * untouched, so this is only ever a fallback and never rewrites better wording.
     */
    public function ensureDeterministic(Location $location): void
    {
        $supported = $this->supported($location);
        $existing = $this->query($location)->whereNull('superseded_at')->pluck('opportunity_key')->flip();
        $seen = [];

        foreach ($supported as $topic) {
            $key = 'analysis:'.$topic;
            if (isset($seen[$topic]) || $existing->has($key)) {
                continue;
            }
            $seen[$topic] = true;
            [$title, $why] = self::DETERMINISTIC[$topic] ?? [null, null];
            if ($title === null || $why === null) {
                continue;
            }
            [$priority, $area, $involvement] = self::TOPICS[$topic];
            $record = GrowthOpportunity::query()->firstOrNew([
                'business_key' => 'location:'.$location->getKey(), 'opportunity_key' => $key, 'scope_key' => 'location:'.$location->getKey(),
            ]);
            if ($record->exists) {
                continue;
            }
            $record->forceFill([
                'uuid' => (string) Str::uuid(),
                'tenant_id' => $location->tenant_id, 'location_id' => $location->getKey(), 'type' => self::TYPE,
                'title' => $title, 'summary' => $why, 'why_it_matters' => $why,
                'evidence' => [
                    'topic' => $topic, 'source' => 'business_analysis', 'keys' => [],
                    'can_change' => $area !== null && (ProfileOpportunityService::AREAS[$area]['action'] ?? null) !== null,
                    'revision' => 'deterministic:'.BusinessIntelligenceContext::VERSION,
                ],
                'score' => ['high' => 80, 'medium' => 50, 'low' => 20][$priority], 'score_breakdown' => [], 'priority' => $priority,
                'owner_involvement' => $involvement,
                'lifecycle_state' => 'new', 'detected_at' => now(), 'evidence_freshness_at' => now(), 'superseded_at' => null,
            ])->save();
        }
    }

    /** @param  array<int, mixed>  $opportunities  verified statements from the newest analysis */
    public function sync(Location $location, array $opportunities, string $revision): void
    {
        $context = $this->context->build($location);
        $supported = $this->supported($location, $context);
        $seen = [];

        foreach ($opportunities as $row) {
            $topic = (string) data_get($row, 'topic');

            if (! in_array($topic, $supported, true) || isset($seen[$topic]) || blank(data_get($row, 'title')) || blank(data_get($row, 'why_it_matters'))) {
                continue;
            }
            $seen[$topic] = true;
            [$priority, $area, $involvement] = self::TOPICS[$topic];
            $record = GrowthOpportunity::query()->firstOrNew([
                'business_key' => 'location:'.$location->getKey(), 'opportunity_key' => 'analysis:'.$topic, 'scope_key' => 'location:'.$location->getKey(),
            ]);
            $state = $record->lifecycle_state;
            $record->forceFill([
                'uuid' => $record->uuid ?: (string) Str::uuid(),
                'tenant_id' => $location->tenant_id, 'location_id' => $location->getKey(), 'type' => self::TYPE,
                'title' => Str::limit((string) $row['title'], 250, ''), 'summary' => (string) $row['why_it_matters'], 'why_it_matters' => (string) $row['why_it_matters'],
                'evidence' => [
                    'topic' => $topic, 'source' => 'business_analysis', 'keys' => array_values((array) data_get($row, 'evidence_keys', [])),
                    'can_change' => $area !== null && (ProfileOpportunityService::AREAS[$area]['action'] ?? null) !== null,
                    'revision' => $revision,
                ],
                'score' => ['high' => 80, 'medium' => 50, 'low' => 20][$priority], 'score_breakdown' => [], 'priority' => $priority,
                'owner_involvement' => $involvement,
                // A decision the owner made is kept; a resolved subject that comes back is new again.
                'lifecycle_state' => in_array($state, self::DECIDED, true) ? $state : 'new',
                'detected_at' => $record->detected_at ?? now(), 'evidence_freshness_at' => now(), 'superseded_at' => null,
            ])->save();
        }

        $this->query($location)->whereNull('superseded_at')->get()->each(function (GrowthOpportunity $record) use ($seen, $supported): void {
            $topic = (string) data_get($record->evidence, 'topic');

            if (isset($seen[$topic]) || in_array($record->lifecycle_state, self::DECIDED, true)) {
                return;
            }
            // The gap closing is completion; an analysis merely not repeating it is not.
            if (! in_array($topic, $supported, true)) {
                $record->forceFill(['lifecycle_state' => 'completed', 'superseded_at' => now()])->save();
            } elseif ($record->evidence_freshness_at?->lt(now()->subDays(14))) {
                $record->forceFill(['lifecycle_state' => 'no_longer_relevant', 'superseded_at' => now()])->save();
            }
        });
    }

    /**
     * What is open now, most important first.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function open(Location $location): Collection
    {
        $records = $this->query($location)->whereNull('superseded_at')->orderByDesc('score')->orderBy('id')->get();

        // The header asks on every screen; the whole context is only needed when there is something to filter.
        if ($records->isEmpty()) {
            return collect();
        }
        $context = $this->context->build($location);
        $supported = $this->supported($location, $context);
        // A later "no" also hides earlier wording, unless the point is that Google still lists the service.
        $declined = $this->context->without($context['services']['declined_terms'], $context['services']['declined_but_listed']);
        $actions = $location->businessActions()->whereNotIn('status', ['rejected', 'superseded', 'retention_expired', 'unsupported'])->latest('id')->limit(100)->get();
        $drafts = $location->businessReviews()->where('reply_status', 'awaiting_approval')->count();

        return $records
            ->filter(fn (GrowthOpportunity $record): bool => in_array(data_get($record->evidence, 'topic'), $supported, true))
            ->reject(fn (GrowthOpportunity $record): bool => $record->lifecycle_state === 'rejected'
                || $this->context->mentionsAny($record->title.' '.$record->why_it_matters, $declined)
                || ($record->lifecycle_state === 'deferred' && $record->updated_at->gt(now()->subDays(14))))
            ->map(function (GrowthOpportunity $record) use ($location, $actions, $drafts): array {
                $topic = (string) data_get($record->evidence, 'topic');
                $area = self::TOPICS[$topic][1];
                $action = $area === null ? null : $actions->firstWhere('registry_key', ProfileOpportunityService::AREAS[$area]['action']);
                $state = match (true) {
                    $action?->status === 'applied_verified' && $action->verified_at !== null && $action->execution_status !== 'applied_verified_simulated' => 'verified_on_google',
                    $action?->status === 'approved' => 'approved',
                    $action?->status === 'awaiting_approval' => 'awaiting_approval',
                    $topic === 'review_replies' && $drafts > 0 => 'awaiting_approval',
                    in_array($record->owner_involvement, ['information', 'confirmation', 'photo'], true) => 'awaiting_information',
                    default => 'new',
                };

                return [
                    'id' => $record->id, 'topic' => $topic, 'title' => $record->title, 'why' => (string) $record->why_it_matters,
                    'priority' => $record->priority, 'state' => $state, 'label' => $this->label($state),
                    'url' => $this->target($location, $topic), 'found_at' => $record->detected_at,
                ];
            })->values();
    }

    /**
     * Why an empty list must not be read as "nothing to improve"; null when a review did finish.
     */
    public function unfinishedReview(Location $location): ?string
    {
        $state = $location->businessAiState()->first();

        if ($state === null) {
            return __("I haven't reviewed this business yet.");
        }

        return match ($state->assessment_status) {
            'queued', 'running' => __("I'm still reviewing this business."),
            'failed' => __("I couldn't finish my last review, so I can't say yet what to improve."),
            default => null,
        };
    }

    public function decide(Location $location, User $user, int $id, string $decision): void
    {
        if (! $this->access->canManage($user, $location)) {
            throw new AuthorizationException;
        }
        abort_unless(in_array($decision, self::DECIDED, true), 422);
        $record = $this->query($location)->whereNull('superseded_at')->findOrFail($id);
        $record->forceFill(['lifecycle_state' => $decision])->save();
    }

    private function query(Location $location): Builder
    {
        return GrowthOpportunity::query()->where('tenant_id', $location->tenant_id)->where('location_id', $location->getKey())->where('type', self::TYPE);
    }

    private function label(string $state): string
    {
        return match ($state) {
            'awaiting_information' => __('Needs your answer'),
            'awaiting_approval' => __('Waiting for your approval'),
            'approved' => __('Approved, not yet on Google'),
            'verified_on_google' => __('Checked on Google'),
            default => __('New'),
        };
    }

    private function target(Location $location, string $topic): string
    {
        $page = match ($topic) {
            'services' => Services::class,
            'photos' => PhotosMedia::class,
            'categories' => Categories::class,
            'reviews', 'review_replies' => ReviewCenter::class,
            default => BusinessProfile::class,
        };

        return $page::getUrl(['location' => $location->getKey()]);
    }
}
