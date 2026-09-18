<?php

namespace App\Services\Greplio\ProfileManager;

use App\Constants\GoogleProfileManager;
use App\Filament\Dashboard\Resources\GooglePosts\GooglePostResource;
use App\Filament\Dashboard\Resources\Reviews\ReviewResource;
use App\Models\GoogleProfileManagerAnalysis;
use App\Models\Location;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\Access\LocationAccessService;
use Illuminate\Support\Collection;

/**
 * Step 28B — the canonical, customer-facing Profile Health read model.
 *
 * It only reads stored plans: nothing here calls an AI provider or Google.
 * One row per location, one fix-first action, at most three next actions, the
 * contextual handoffs that belong to other Greplio workflows, and a data
 * warning only when a real internal conflict exists.
 */
class GoogleProfileManagerProductionService
{
    public const STATE_PENDING = 'pending';

    private const PANEL = 'dashboard';

    /**
     * @var array<int, Tenant|null>
     */
    private array $tenantCache = [];

    public function __construct(
        private readonly GoogleProfileFactsBuilder $facts,
        private readonly GoogleProfilePlaybookService $playbook,
        private readonly LocationAccessService $locationAccess,
    ) {}

    /**
     * The canonical switch. Off = the legacy flat profile checklist.
     */
    public function enabled(): bool
    {
        return (bool) config('services.greplio.google_profile_manager_canonical_enabled', false);
    }

    /**
     * Analysis is async only. With a sync queue the dispatch would run the paid
     * provider call inline inside the sync request, so it is skipped instead.
     */
    public function shouldQueueAnalysis(): bool
    {
        return $this->enabled() && config('queue.default') !== 'sync';
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    public function plansForTenant(int $tenantId, ?User $user = null, ?Tenant $tenant = null): Collection
    {
        $locations = Location::query()
            ->where('tenant_id', $tenantId)
            ->when($user !== null && $tenant !== null, function ($query) use ($user, $tenant): void {
                $accessible = $this->locationAccess->accessibleLocationIds($user, $tenant);
                $query->whereIn('id', $accessible->isEmpty() ? [0] : $accessible);
            })
            ->orderBy('name')
            ->get();

        return $locations->map(fn (Location $location): array => $this->planForLocation($location));
    }

    /**
     * @return array<string, mixed>
     */
    public function planForLocation(Location $location): array
    {
        $analysis = $this->latestAnalysis($location);
        $playbookSummary = $this->playbook->summary();
        $context = $this->facts->build($location, $playbookSummary['hash'], GoogleProfileManagerIntelligenceEngine::PROMPT_VERSION);
        $fingerprintCurrent = $analysis !== null && $analysis->context_fingerprint === $context['fingerprint'];
        $sourceFacts = (array) ($analysis?->facts ?? $context['facts']);
        $topAction = is_array($analysis?->top_action) ? $analysis->top_action : null;
        $nextActions = [];

        foreach ((array) ($analysis?->other_actions ?? []) as $action) {
            if (is_array($action)) {
                $nextActions[] = $this->actionView($action, $location);
            }
        }

        $state = $analysis === null ? self::STATE_PENDING : $this->stateKey((string) $analysis->profile_state);

        return [
            'location_id' => (int) $location->id,
            'location_name' => (string) $location->name,
            'location_city' => trim(implode(', ', array_filter([(string) $location->city, (string) $location->state]))),
            'category' => (string) (data_get($sourceFacts, 'verified_profile.primary_category') ?? ''),
            'state' => $state,
            'state_label' => $this->stateLabel($state),
            'state_tone' => $this->stateTone($state),
            'fix_first' => $topAction === null ? null : $this->actionView($topAction, $location),
            'next_actions' => $nextActions,
            'what_looks_good' => array_slice(array_values(array_filter((array) ($analysis?->what_is_good ?? []), 'is_string')), 0, 3),
            'other_improvements_count' => count($nextActions) + count((array) ($analysis?->deferred_actions ?? [])),
            'signals' => $this->signals($analysis, $location),
            'data_warning' => $this->dataWarning($analysis),
            'profile_summary' => $this->profileSummary($sourceFacts, $location),
            'plan_facts' => $sourceFacts,
            'plan_fingerprint' => $analysis?->context_fingerprint,
            'plan_analyzed_at' => $this->iso($analysis?->analyzed_at),
            'refresh_pending' => $analysis !== null && ! $fingerprintCurrent,
            'has_plan' => $analysis !== null,
        ];
    }

    public function latestAnalysis(Location $location): ?GoogleProfileManagerAnalysis
    {
        return GoogleProfileManagerAnalysis::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->where('prompt_version', GoogleProfileManagerIntelligenceEngine::PROMPT_VERSION)
            ->where('contract_valid', true)
            ->orderByDesc('analyzed_at')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Locations whose stored plan is missing or no longer matches the current
     * verified facts, playbook and prompt version.
     *
     * @return array<int, int>
     */
    public function staleLocationIds(Tenant $tenant): array
    {
        $playbookSummary = $this->playbook->summary();
        $stale = [];

        foreach (Location::query()->where('tenant_id', $tenant->id)->orderBy('id')->get() as $location) {
            $analysis = $this->latestAnalysis($location);

            if ($analysis === null) {
                $stale[] = (int) $location->id;

                continue;
            }

            $context = $this->facts->build($location, $playbookSummary['hash'], GoogleProfileManagerIntelligenceEngine::PROMPT_VERSION);

            if ($analysis->context_fingerprint !== $context['fingerprint']) {
                $stale[] = (int) $location->id;
            }
        }

        return $stale;
    }

    /**
     * @param  array<string, mixed>  $action
     * @return array<string, mixed>
     */
    private function actionView(array $action, Location $location): array
    {
        $capability = (string) ($action['action_capability'] ?? GoogleProfileManager::CAPABILITY_OPEN_GOOGLE);
        $issueCode = (string) ($action['issue_code'] ?? '');
        $isPost = str_contains($issueCode, 'post');
        $url = null;
        $buttonLabel = null;

        if ($capability === GoogleProfileManager::CAPABILITY_GREPLIO_CAN_DO && $isPost) {
            $url = $this->resourceUrl($location, GooglePostResource::class, 'create');
            $buttonLabel = __('Create Google Post');
        } elseif ($capability === GoogleProfileManager::CAPABILITY_OPEN_GOOGLE) {
            $url = $this->externalUrl($location);
            $buttonLabel = __('Open Google');
        }

        return [
            'issue_code' => $issueCode,
            'title' => (string) ($action['title'] ?? ''),
            'why' => (string) ($action['why_it_matters'] ?? ''),
            'action' => (string) ($action['recommended_action'] ?? ''),
            'capability' => $capability,
            'action_capability' => $capability,
            'capability_label' => match ($capability) {
                GoogleProfileManager::CAPABILITY_GREPLIO_CAN_DO => __('Greplio can do this'),
                GoogleProfileManager::CAPABILITY_NEEDS_CUSTOMER_INFO => __('Needs your details'),
                default => __('You change this in Google'),
            },
            'url' => $url,
            'button_label' => $buttonLabel,
            'needs_customer_info' => $capability === GoogleProfileManager::CAPABILITY_NEEDS_CUSTOMER_INFO,
        ];
    }

    private function externalUrl(Location $location): string
    {
        if (filled($location->google_maps_url)) {
            return (string) $location->google_maps_url;
        }

        return 'https://www.google.com/maps/search/?api=1&query='.urlencode(trim((string) $location->name.' '.(string) $location->formatted_address));
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function signals(?GoogleProfileManagerAnalysis $analysis, Location $location): array
    {
        $signals = [];

        foreach ((array) ($analysis?->context_signals ?? []) as $signal) {
            if (! is_array($signal)) {
                continue;
            }

            if (($signal['workflow'] ?? null) === 'reviews') {
                $signals[] = [
                    'workflow' => 'reviews',
                    'message' => (string) ($signal['message'] ?? ''),
                    'count' => (int) ($signal['count'] ?? 0),
                    'label' => __('Open Reviews'),
                    'url' => $this->resourceUrl($location, ReviewResource::class, 'index'),
                ];
            }
        }

        $signals[] = [
            'workflow' => 'google_posts',
            'message' => __('Publish a business update so customers see current information.'),
            'count' => null,
            'label' => __('Open Google Posts'),
            'url' => $this->resourceUrl($location, GooglePostResource::class, 'index'),
        ];

        return $signals;
    }

    /**
     * Resource URLs must resolve against the dashboard panel explicitly: the
     * service is also called from console/tests where no panel is current.
     *
     * @param  class-string  $resource
     */
    private function resourceUrl(Location $location, string $resource, string $page): string
    {
        return $resource::getUrl(
            $page,
            panel: self::PANEL,
            tenant: $this->tenantFor($location),
        );
    }

    private function tenantFor(Location $location): ?Tenant
    {
        if (! array_key_exists($location->tenant_id, $this->tenantCache)) {
            $this->tenantCache[$location->tenant_id] = Tenant::query()->find($location->tenant_id);
        }

        return $this->tenantCache[$location->tenant_id];
    }

    /**
     * @return array<string, string>|null
     */
    private function dataWarning(?GoogleProfileManagerAnalysis $analysis): ?array
    {
        foreach ((array) ($analysis?->warnings ?? []) as $warning) {
            if (! is_array($warning) || ($warning['class'] ?? null) !== 'greplio_record_needs_review') {
                continue;
            }

            return [
                'title' => __('We found conflicting address information in Greplio'),
                'message' => __('Confirm the correct address before changing either system.'),
            ];
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $facts
     * @return array<int, array{label: string, value: string}>
     */
    private function profileSummary(array $facts, Location $location): array
    {
        $verified = (array) ($facts['verified_profile'] ?? []);
        $observed = (array) ($facts['greplio_observed'] ?? []);
        $hours = (int) ($verified['hours_days_covered'] ?? 0);
        $rows = [
            ['label' => __('Category'), 'value' => (string) ($verified['primary_category'] ?? '')],
            ['label' => __('Phone'), 'value' => (string) ($verified['phone'] ?? '')],
            ['label' => __('Website'), 'value' => (string) ($verified['website'] ?? '')],
            ['label' => __('Hours'), 'value' => $hours > 0 ? __(':count days a week', ['count' => $hours]) : ''],
            ['label' => __('Photos'), 'value' => ($verified['total_photos'] ?? null) !== null ? (string) $verified['total_photos'] : ''],
            ['label' => __('Recent posts'), 'value' => ($observed['posts_observed_count'] ?? null) !== null ? (string) $observed['posts_observed_count'] : ''],
            ['label' => __('Address'), 'value' => (string) ($location->formatted_address ?? '')],
        ];

        return array_values(array_filter($rows, fn (array $row): bool => trim($row['value']) !== ''));
    }

    /**
     * Timestamps are date-cast at runtime but typed as strings by static
     * analysis, so both shapes are normalized here.
     */
    private function iso(mixed $value): ?string
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format(\DateTimeInterface::ATOM);
        }

        return is_string($value) && $value !== '' ? $value : null;
    }

    private function stateKey(string $state): string
    {
        return match ($state) {
            GoogleProfileManager::STATE_FIX_FIRST => 'fix_first',
            GoogleProfileManager::STATE_UP_TO_DATE => 'up_to_date',
            default => 'improve',
        };
    }

    public function stateLabel(string $state): string
    {
        return match ($state) {
            'fix_first' => __('Fix first'),
            'up_to_date' => __('Up to date'),
            self::STATE_PENDING => __('Preparing plan'),
            default => __('Improve'),
        };
    }

    public function stateTone(string $state): string
    {
        return match ($state) {
            'fix_first' => 'warning',
            'up_to_date' => 'success',
            self::STATE_PENDING => 'gray',
            default => 'info',
        };
    }
}
