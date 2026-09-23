<?php

namespace App\Services\Greplio\ProfileManager;

use App\Constants\GoogleProfileHealthIssueStatus;
use App\Models\GoogleProfileHealthIssue;
use App\Models\GoogleProfileHealthPreparation;
use App\Models\Location;
use App\Models\LocationSeoSuggestion;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\Access\LocationAccessService;
use App\Services\Greplio\ContentIdeas\ContentOpportunityPreparedStateResolver;
use App\Services\Greplio\GoogleProfileHealthService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Step 35B — the canonical customer contract for Google Profile Health.
 *
 * Deterministic only: it groups stored issues into one customer task per
 * underlying job, orders the groups by the approved Step 35A tiers, resolves
 * the three customer states (READY FOR YOU / NEEDS YOU / MONITORING) and states
 * the capability truthfully. No AI, no provider call, no Google write.
 */
class ProfileHealthCustomerContract
{
    public const STATE_READY_FOR_YOU = 'ready_for_you';

    public const STATE_NEEDS_YOU = 'needs_you';

    public const STATE_MONITORING = 'monitoring';

    public const CAPABILITY_PREPARED = 'GREPLIO_PREPARED';

    public const CAPABILITY_CUSTOMER = 'CUSTOMER_ACTION_REQUIRED';

    public const CAPABILITY_MONITOR = 'MONITOR_ONLY';

    public const CAPABILITY_HIDDEN = 'DO_NOT_SURFACE';

    public const GOOGLE_EDITOR_URL = 'https://business.google.com/';

    /** Issue keys that never become a customer Profile Health task. */
    public const HIDDEN_KEYS = ['publish_google_post', 'profile_data_conflict', 'internal_data_conflict', 'internal_data_conflict_review'];

    /**
     * group => [label, tier, capability, why]
     *
     * @var array<string, array{label: string, tier: int}>
     */
    public const GROUPS = [
        'contact_details' => ['label' => 'Contact details', 'tier' => 1],
        'hours' => ['label' => 'Business hours', 'tier' => 1],
        'profile_category' => ['label' => 'Business category', 'tier' => 2],
        'business_information' => ['label' => 'Business information', 'tier' => 3],
        'photos_branding' => ['label' => 'Photos and branding', 'tier' => 4],
        'profile_access' => ['label' => 'Profile access', 'tier' => 5],
        'posting' => ['label' => 'Google Post activity', 'tier' => 6],
    ];

    /** @var array<string, string> */
    private const KEY_GROUP = [
        'missing_phone' => 'contact_details',
        'missing_website' => 'contact_details',
        'missing_hours' => 'hours',
        'missing_special_hours' => 'hours',
        'missing_primary_category' => 'profile_category',
        'missing_description' => 'business_information',
        'missing_services' => 'business_information',
        'missing_attributes' => 'business_information',
        'missing_booking_link' => 'business_information',
        'missing_logo' => 'photos_branding',
        'missing_cover_photo' => 'photos_branding',
        'weak_photos' => 'photos_branding',
        'unclaimed_profile' => 'profile_access',
        'publish_google_post' => 'posting',
        'profile_data_conflict' => 'posting',
    ];

    /** @var array<string, string> */
    private const GROUP_ACTIONS = [
        'contact_details' => 'Add your phone number and website',
        'hours' => 'Confirm your opening hours',
        'profile_category' => 'Confirm your business category',
        'business_information' => 'Improve your business information',
        'photos_branding' => 'Add photos and a logo',
        'profile_access' => 'Check that you have owner access',
    ];

    /** Stable order inside a tier. */
    private const KEY_WEIGHT = [
        'missing_phone' => 1,
        'missing_website' => 2,
        'missing_hours' => 3,
        'missing_primary_category' => 4,
    ];

    public function __construct(
        private readonly GoogleProfileFactsBuilder $facts,
        private readonly LocationAccessService $locationAccess,
        private readonly ContentOpportunityPreparedStateResolver $preparedPosts,
    ) {}

    /**
     * The main location manager: one row per location, one primary task each.
     *
     * @return array{summary: array<string, int>, locations: array<int, array<string, mixed>>}
     */
    public function board(Tenant $tenant, ?User $user = null): array
    {
        $locations = Location::query()
            ->where('tenant_id', $tenant->id)
            ->when($user !== null, function ($query) use ($user, $tenant): void {
                $accessible = $this->locationAccess->accessibleLocationIds($user, $tenant);
                $query->whereIn('id', $accessible->isEmpty() ? [0] : $accessible->all());
            })
            ->orderBy('name')
            ->get();

        $cards = [];
        $summary = [
            'locations' => 0,
            'need_attention' => 0,
            'ready_for_review' => 0,
            'waiting_verification' => 0,
            'monitoring' => 0,
        ];

        foreach ($locations as $location) {
            $card = $this->card($location);
            $cards[] = $card;
            $summary['locations']++;

            match ($card['state']) {
                self::STATE_READY_FOR_YOU => $summary['ready_for_review']++,
                self::STATE_NEEDS_YOU => $summary['need_attention']++,
                default => $summary['monitoring']++,
            };

            if ($card['waiting_verification'] > 0) {
                $summary['waiting_verification']++;
            }
        }

        return ['summary' => $summary, 'locations' => $cards];
    }

    /**
     * @return array<string, mixed>
     */
    public function card(Location $location): array
    {
        $tasks = $this->tasks($location);
        $primary = $this->primaryTask($tasks);
        $issues = $this->openIssues($location);
        $waitingVerification = $issues->filter(fn (GoogleProfileHealthIssue $issue): bool => $issue->isResolved() && ! $issue->isVerifiedFixed())->count();

        return [
            'location_id' => (int) $location->id,
            'location' => (string) $location->name,
            'city' => trim(implode(', ', array_filter([(string) $location->city, (string) $location->state]))),
            'state' => $primary['state'] ?? self::STATE_MONITORING,
            'status_label' => $this->stateLabel($primary['state'] ?? self::STATE_MONITORING),
            'most_important' => $primary['action'] ?? __('Nothing to fix right now'),
            'greplio_status' => $primary['greplio_status'] ?? __('Greplio keeps checking your profile'),
            'action_label' => $primary['action_label'] ?? null,
            'action_url' => $primary['destination'] ?? null,
            'action_group' => $primary['group'] ?? null,
            'last_checked' => $this->lastCheckedLabel($location),
            'secondary_count' => max(0, count($tasks) - ($primary === null ? 0 : 1)),
            'waiting_verification' => $waitingVerification,
            'monitoring_note' => $this->monitoringNote($tasks, $primary),
            'post_handoff' => $this->postHandoff($location),
        ];
    }

    /**
     * The drawer payload: one primary task, grouped secondary tasks, history.
     *
     * @return array<string, mixed>
     */
    public function detail(Location $location): array
    {
        $tasks = $this->tasks($location);
        $primary = $this->primaryTask($tasks);
        $secondary = array_values(array_filter($tasks, fn (array $task): bool => $primary === null || $task['group'] !== $primary['group']));

        return [
            'location' => (string) $location->name,
            'last_checked' => $this->lastCheckedLabel($location),
            'profile_summary' => $this->profileSummary($location),
            'primary' => $primary,
            'secondary' => $secondary,
            'what_looks_good' => $this->whatLooksGood($location),
            'history' => $this->history($location),
            'post_handoff' => $this->postHandoff($location),
        ];
    }

    /**
     * Grouped customer tasks for one location.
     *
     * @return array<int, array<string, mixed>>
     */
    public function tasks(Location $location): array
    {
        $context = $this->facts->build($location, null, GoogleProfileManagerIntelligenceEngine::PROMPT_VERSION);
        $fingerprint = app(ProfileBusinessInformationPreparer::class)->groundingFingerprint((array) ($context['facts'] ?? []));
        $preparation = $this->currentPreparation($location, $fingerprint);
        $groups = [];

        foreach ($this->openIssues($location) as $issue) {
            $key = (string) $issue->issue_key;

            if (in_array($key, self::HIDDEN_KEYS, true)) {
                continue;
            }

            if ($issue->verificationResult() === GoogleProfileIssuePredicate::RESULT_FIXED) {
                /* The predicate already proved this is gone. */
                continue;
            }

            $group = self::KEY_GROUP[$key] ?? null;

            if ($group === null) {
                continue;
            }

            $groups[$group]['issues'][] = $issue;
            $weight = self::KEY_WEIGHT[$key] ?? 50;
            $candidate = [self::GROUPS[$group]['tier'], $weight];
            $current = $groups[$group]['sort'] ?? null;

            if ($current === null || $candidate < $current) {
                $groups[$group]['sort'] = $candidate;
                $groups[$group]['representative'] = $issue;
            }
        }

        uasort($groups, fn (array $a, array $b): int => $a['sort'] <=> $b['sort']);
        $tasks = [];

        foreach ($groups as $group => $payload) {
            $issues = $payload['issues'];
            $representative = $payload['representative'];
            $state = $this->groupState($group, $issues, $preparation);

            $tasks[] = [
                'group' => (string) $group,
                'label' => self::GROUPS[$group]['label'],
                'tier' => self::GROUPS[$group]['tier'],
                'state' => $state,
                'state_label' => $this->stateLabel($state),
                'capability' => $this->groupCapability($group, $state),
                'action' => $this->groupAction($group),
                'action_label' => $this->groupActionLabel($group, $state),
                'destination' => $this->groupDestination($group, $state),
                'greplio_status' => $this->groupGreplioStatus($group, $state),
                'why' => $this->groupWhy($group, $representative),
                'steps' => $this->groupSteps($issues, $group),
                'issues' => array_map(fn (GoogleProfileHealthIssue $issue): array => [
                    'id' => (int) $issue->getKey(),
                    'title' => (string) $issue->title,
                    'status' => (string) $issue->status,
                ], $issues),
                'prepared' => $group === 'business_information' && $preparation !== null ? [
                    'description' => $preparation->description(),
                    'services' => $preparation->services(),
                    'attributes' => $preparation->attributes(),
                    'generated_at' => optional($preparation->generated_at)->toIso8601String(),
                ] : null,
                'verification' => $this->verificationPlan($group),
                'owner_access_conditional' => $group === 'profile_access',
            ];
        }

        return $tasks;
    }

    /**
     * @return Collection<int, GoogleProfileHealthIssue>
     */
    public function openIssues(Location $location): Collection
    {
        return GoogleProfileHealthIssue::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->where('status', GoogleProfileHealthIssueStatus::NEEDS_ACTION)
            ->orderBy('id')
            ->get();
    }

    /**
     * @return Collection<int, GoogleProfileHealthIssue>
     */
    public function history(Location $location): Collection
    {
        return GoogleProfileHealthIssue::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->whereIn('status', [GoogleProfileHealthIssueStatus::RESOLVED, GoogleProfileHealthIssueStatus::DISMISSED])
            ->orderByDesc('updated_at')
            ->limit(10)
            ->get();
    }

    /**
     * @param  array<int, array<string, mixed>>  $tasks
     * @return array<string, mixed>|null
     */
    private function primaryTask(array $tasks): ?array
    {
        /*
         * Tasks are already ordered by the approved tiers. The most important
         * thing is the highest-tier task that asks for the customer or is ready
         * for review; a monitoring-only condition never becomes the headline.
         */
        foreach ($tasks as $task) {
            if (in_array($task['state'], [self::STATE_NEEDS_YOU, self::STATE_READY_FOR_YOU], true)) {
                return $task;
            }
        }

        /*
         * Only monitoring work left: there is no customer task, and the card
         * must say so instead of inventing a CTA.
         */
        return null;
    }

    /**
     * @param  array<int, GoogleProfileHealthIssue>  $issues
     */
    private function groupState(string $group, array $issues, ?GoogleProfileHealthPreparation $preparation): string
    {
        if ($group === 'business_information' && $preparation !== null) {
            $hasPreparedContent = $preparation->description() !== '' || $preparation->services() !== [] || $preparation->attributes() !== [];

            if ($hasPreparedContent) {
                return self::STATE_READY_FOR_YOU;
            }
        }

        if ($group === 'hours') {
            $onlySpecialHours = count(array_filter($issues, fn (GoogleProfileHealthIssue $issue): bool => (string) $issue->issue_key !== 'missing_special_hours')) === 0;

            if ($onlySpecialHours) {
                return self::STATE_MONITORING;
            }
        }

        return self::STATE_NEEDS_YOU;
    }

    private function groupCapability(string $group, string $state): string
    {
        if ($state === self::STATE_READY_FOR_YOU) {
            return self::CAPABILITY_PREPARED;
        }

        if ($state === self::STATE_MONITORING) {
            return self::CAPABILITY_MONITOR;
        }

        return self::CAPABILITY_CUSTOMER;
    }

    private function groupAction(string $group): string
    {
        return (string) (self::GROUP_ACTIONS[$group] ?? self::GROUPS[$group]['label'] ?? 'Improve your profile');
    }

    private function groupActionLabel(string $group, string $state): ?string
    {
        if ($state === self::STATE_MONITORING) {
            return null;
        }

        if ($state === self::STATE_READY_FOR_YOU) {
            return __('Review suggestion');
        }

        return $group === 'business_information' || $group === 'profile_access'
            ? __('Review and update')
            : __('Fix in Google');
    }

    private function groupDestination(string $group, string $state): ?string
    {
        if ($state === self::STATE_MONITORING) {
            return null;
        }

        return self::GOOGLE_EDITOR_URL;
    }

    private function groupGreplioStatus(string $group, string $state): string
    {
        if ($state === self::STATE_READY_FOR_YOU) {
            return __('Greplio prepared wording for you');
        }

        if ($state === self::STATE_MONITORING) {
            return __('Greplio keeps watching this');
        }

        return match ($group) {
            'contact_details' => __('You need to update Google'),
            'hours' => __('You need to update Google'),
            'profile_category' => __('You need to update Google'),
            'business_information' => __('You need to update Google'),
            'photos_branding' => __('You need to add these in Google'),
            'profile_access' => __('Please confirm this once'),
            default => __('You need to check this'),
        };
    }

    private function groupWhy(string $group, GoogleProfileHealthIssue $representative): string
    {
        if ($group === 'profile_access') {
            return __('Owner access is what lets you keep every other detail accurate. If you already manage this profile, no action is needed.');
        }

        return trim((string) $representative->why_it_matters);
    }

    /**
     * @param  array<int, GoogleProfileHealthIssue>  $issues
     * @return array<int, string>
     */
    private function groupSteps(array $issues, string $group): array
    {
        $steps = [];

        foreach ($issues as $issue) {
            foreach ((array) ($issue->how_to_fix_steps ?? []) as $step) {
                if (is_string($step) && trim($step) !== '') {
                    $steps[] = trim($step);
                }
            }
        }

        $steps = array_values(array_unique($steps));

        return array_slice($steps, 0, $group === 'business_information' ? 6 : 4);
    }

    private function verificationPlan(string $group): string
    {
        return match ($group) {
            'business_information' => __('After you update Google, Greplio will re-read your profile and confirm the change on the next check.'),
            'profile_access' => __('Greplio keeps checking what the profile shows about owner verification.'),
            'photos_branding' => __('Greplio will re-count your photos and confirm the logo on the next profile check.'),
            default => __('Greplio will re-read your profile and confirm the change on the next check.'),
        };
    }

    private function currentPreparation(Location $location, string $fingerprint): ?GoogleProfileHealthPreparation
    {
        $preparation = GoogleProfileHealthPreparation::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->where('artifact_type', GoogleProfileHealthPreparation::TYPE_BUSINESS_INFORMATION)
            ->first();

        if ($preparation === null) {
            return null;
        }

        /* Stale prepared wording must never render after the facts changed. */
        return $preparation->isCurrent($fingerprint) ? $preparation : null;
    }

    /**
     * Step 35B — the Google Posts handoff. Profile Health never creates a
     * posting task; it only points at real prepared work.
     *
     * @return array<string, mixed>|null
     */
    private function postHandoff(Location $location): ?array
    {
        $drafts = LocationSeoSuggestion::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->whereIn('publish_status', ['ready', 'scheduled'])
            ->orderByDesc('id')
            ->limit(10)
            ->get()
            ->filter(fn (LocationSeoSuggestion $post): bool => $this->preparedPosts->hasUsableCopy($post));

        if ($drafts->isEmpty()) {
            return null;
        }

        return [
            'message' => __('Greplio already has a post ready'),
            'count' => $drafts->count(),
            'post_id' => (int) $drafts->first()->getKey(),
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $tasks
     */
    private function monitoringNote(array $tasks, ?array $primary): string
    {
        if ($primary !== null && $primary['state'] !== self::STATE_MONITORING) {
            return __('Greplio checks this location automatically.');
        }

        return __('Profile looks good based on the latest check.');
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function whatLooksGood(Location $location): array
    {
        $context = $this->facts->build($location, null, GoogleProfileManagerIntelligenceEngine::PROMPT_VERSION);
        $verified = (array) ($context['facts']['verified_profile'] ?? []);
        $strengths = [];

        if (filled($verified['primary_category'] ?? null)) {
            $strengths[] = __('Your business category is set.');
        }

        if (($verified['hours_present'] ?? false) === true) {
            $strengths[] = __('Your opening hours are published.');
        }

        if (($verified['logo_present'] ?? false) === true) {
            $strengths[] = __('You have a logo on the profile.');
        }

        if (((int) ($verified['total_photos'] ?? 0)) >= GoogleProfileHealthService::PHOTO_MINIMUM) {
            $strengths[] = __('You already have a good set of photos.');
        }

        if (filled($verified['website'] ?? null)) {
            $strengths[] = __('Your website link is published.');
        }

        return array_slice($strengths, 0, 3);
    }

    private function profileSummary(Location $location): string
    {
        $context = $this->facts->build($location, null, GoogleProfileManagerIntelligenceEngine::PROMPT_VERSION);
        $verified = (array) ($context['facts']['verified_profile'] ?? []);
        $category = $this->categoryLabel($verified['primary_category'] ?? null);
        $photos = ($verified['total_photos'] ?? null) !== null ? (int) $verified['total_photos'] : null;
        $parts = array_values(array_filter([
            $category,
            $photos !== null ? $photos.' '.($photos === 1 ? __('photo') : __('photos')) : null,
            filled($verified['rating'] ?? null) ? number_format((float) $verified['rating'], 1).' ★' : null,
        ]));

        return implode(' · ', $parts);
    }

    /**
     * Google sometimes hands back a machine slug for the primary category
     * ("dental_clinic"). Customers must never see the raw value.
     */
    private function categoryLabel(mixed $category): ?string
    {
        if (! filled($category)) {
            return null;
        }

        $label = trim((string) preg_replace('/[_-]+/', ' ', trim((string) $category)));

        return $label === '' ? null : Str::ucfirst($label);
    }

    private function lastCheckedLabel(Location $location): string
    {
        $latest = GoogleProfileHealthIssue::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->max('last_verified_at');

        if ($latest === null) {
            return __('Not checked yet');
        }

        $at = Carbon::parse($latest);

        return $at->isToday() ? __('Today') : $at->diffForHumans();
    }

    private function stateLabel(string $state): string
    {
        return match ($state) {
            self::STATE_READY_FOR_YOU => __('Ready for you'),
            self::STATE_NEEDS_YOU => __('Needs you'),
            default => __('Monitoring'),
        };
    }
}
