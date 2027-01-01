<?php

namespace App\Filament\Dashboard\Pages;

use App\Models\BusinessAction;
use App\Models\BusinessGrowthPlan;
use App\Models\GrowthOpportunity;
use App\Models\GrowthOpportunityDecision;
use App\Models\Location;
use App\Models\ProfileAudit;
use App\Models\ProfileGuardScan;
use App\Models\ProfileSnapshot;
use App\Services\BusinessTwin\BusinessCategoryResolver;
use App\Services\BusinessTwin\BusinessMarketResolver;
use App\Services\GoogleBusiness\BundleSocialClient;
use App\Services\LocationAccessService;
use App\Services\ProfileOptimization\GoogleProfileReadService;
use App\Services\ProfileOptimization\GrowthActionBridge;
use App\Services\ProfileOptimization\ProfileChangeExecutionService;
use App\Services\ProfileOptimization\ProfileDescriptionDrafter;
use App\Services\ProfileOptimization\ProfileOpportunityService;
use App\Services\ProfileOptimization\ProfileOptimizationException;
use App\Services\ProfileOptimization\ProfileOptimizationService;
use App\Services\ProfileOptimization\ProfileProposalService;
use App\Services\ProfileOptimization\ProfileQuestionService;
use App\Services\ProfileOptimization\ProfileValueFormatter;
use App\Services\ProfileOptimization\SimulatedExecutionGuard;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Livewire\WithFileUploads;

class ProfileOptimization extends Page
{
    protected string $view = 'filament.dashboard.pages.profile-optimization';

    protected static ?string $slug = 'locations/{location}/profile';

    use WithFileUploads;

    public int $locationId = 0;

    /** Profile area whose form is open. */
    public ?string $editing = null;

    /** @var array<string, mixed> */
    public array $input = [];

    /** Canonical category name => localized display label, used by the category picker. */
    public array $categoryChoices = [];

    public string $categorySearch = '';

    public $photo = null;

    public static function shouldRegisterNavigation(): bool
    {
        return false;
    }

    public function mount(int|string|null $location = null): void
    {
        $this->locationId = (int) $location;
        $this->syncWithProfile($this->location());
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    public function questions(): Collection
    {
        return app(ProfileQuestionService::class)->questions($this->location());
    }

    public function answer(string $key, string $answer): void
    {
        $question = $this->questions()->firstWhere('key', $key);
        abort_if($question === null, 404);

        if ($answer === 'change') {
            $this->edit($question['area']);

            return;
        }

        app(ProfileQuestionService::class)->answer($this->location(), auth()->user(), $key, $answer);
        Notification::make()
            ->title($question['attribute'] !== null && in_array($answer, ['yes', 'no'], true)
                ? __('Saved. I prepared the exact change for you to approve.')
                : __('Saved. I will not ask you that again for a while.'))
            ->success()
            ->send();
    }

    public function checkGoogle(): void
    {
        $location = $this->location();
        abort_unless($this->canManageLocation($location), 403);

        try {
            $snapshot = app(GoogleProfileReadService::class)->refresh($location, force: true);

            if ($snapshot->status === 'failed') {
                $location->forceFill([
                    'google_connection_status' => 'connecting',
                    'google_connected_at' => null,
                ])->save();
                Notification::make()->title(__("I couldn't read your profile from Google just now."))->danger()->send();

                return;
            }

            $location->forceFill([
                'google_connection_status' => 'connected',
                'google_connected_at' => now(),
            ])->save();
        } catch (ProfileOptimizationException) {
            Notification::make()->title(__("I couldn't read your profile from Google just now."))->danger()->send();

            return;
        }

        $this->syncWithProfile($location);
        Notification::make()->title(__('I read your profile from Google again.'))->success()->send();
    }

    /** Compares open changes with the latest profile read; calls no provider. */
    private function syncWithProfile(Location $location): void
    {
        $snapshot = app(ProfileOpportunityService::class)->snapshot($location);

        if ($snapshot !== null) {
            app(ProfileChangeExecutionService::class)->reconcile($location, $snapshot);
            app(ProfileProposalService::class)->invalidateStale($location);
        }
    }

    public function getTitle(): string
    {
        return __('Profile growth plan');
    }

    public function getSubheading(): ?string
    {
        return __('What I found, prepared and finished, and where I need your decision.');
    }

    /**
     * Lifecycle-aware summary derived from the authoritative action and
     * opportunity state. The stored audit summary is AI interpretation from
     * review time and must never contradict the current action state.
     */
    public function atAGlanceSummary(): string
    {
        $location = $this->location();
        $open = $location->businessActions()
            ->whereIn('status', ['awaiting_approval', 'approved'])
            ->latest('updated_at')
            ->first();
        $latestCompleted = $location->businessActions()
            ->whereIn('execution_status', ['applied_verified', 'applied_verified_simulated', 'submitted_awaiting_google_review'])
            ->latest('updated_at')
            ->first();

        if ($open?->status === 'awaiting_approval') {
            return __('I prepared an exact change and it is waiting for your approval.');
        }

        if ($open?->status === 'approved') {
            return config('services.profile_optimization.public_write_enabled', false)
                ? __('You approved this. It is waiting to be sent to Google.')
                : __('You approved this. Automatic publishing is not available yet, so nothing has changed on Google.');
        }

        if ($latestCompleted !== null) {
            return match ($latestCompleted->execution_status) {
                'applied_verified' => __('A change was applied and verified on Google.'),
                'submitted_awaiting_google_review' => __('A change was sent to Google and is waiting for confirmation.'),
                'applied_verified_simulated' => __('A simulated change was applied and verified within the simulation. Google was not changed.'),
                default => __('The latest change is being confirmed.'),
            };
        }

        if ($this->actionOpportunities()->isNotEmpty()) {
            return __('I found confirmed improvements that are ready to prepare. Nothing has been prepared yet.');
        }

        return (string) $this->latestAudit()?->summary;
    }

    public function latestAudit(): ?ProfileAudit
    {
        return $this->location()->profileAudits()
            ->whereIn('status', ['completed', 'completed_partial'])
            ->latest()
            ->first();
    }

    public function latestAuditAttempt(): ?ProfileAudit
    {
        return $this->location()->profileAudits()->latest()->first();
    }

    public function latestProfileRead(): ?ProfileSnapshot
    {
        return $this->location()->profileSnapshots()
            ->where('provider', 'bundle_social')
            ->latest('captured_at')
            ->latest('id')
            ->first();
    }

    public function profileReadFailed(): bool
    {
        $latest = $this->latestProfileRead();

        return $latest !== null && in_array($latest->status, ['failed', 'unavailable'], true);
    }

    public function lastSuccessfulProfileRead(): ?ProfileSnapshot
    {
        return $this->location()->profileSnapshots()
            ->where('provider', 'bundle_social')
            ->whereIn('status', ['completed', 'partial'])
            ->latest('captured_at')
            ->latest('id')
            ->first();
    }

    public function profileReadStale(): bool
    {
        if ($this->location()->google_connection_status !== 'connected') {
            return false;
        }

        $latest = $this->location()->profileSnapshots()
            ->where('provider', 'bundle_social')
            ->whereIn('status', ['completed', 'partial'])
            ->latest('captured_at')
            ->latest('id')
            ->first();

        return $latest !== null && $latest->expires_at?->isPast() === true;
    }

    public function activePlan(): ?BusinessGrowthPlan
    {
        return $this->location()->businessGrowthPlans()->where('status', 'active')->latest('version')->first();
    }

    /**
     * History spans every plan, so a new review never hides what happened before.
     */
    public function completedActions(): Collection
    {
        return $this->location()->businessActions()
            ->whereIn('execution_status', ['applied_verified', 'applied_verified_simulated', 'submitted_awaiting_google_review'])
            ->latest('updated_at')
            ->limit(10)
            ->get();
    }

    /**
     * Decisions that have not (or not yet) changed the Google profile.
     */
    public function openHistory(): Collection
    {
        return $this->location()->businessActions()
            ->where(fn ($query) => $query
                ->whereIn('status', ['approved', 'applying', 'failed', 'declined'])
                ->orWhere(fn ($returned) => $returned->where('status', 'needs_confirmation')->whereNotNull('failure_message')))
            ->latest('updated_at')
            ->limit(10)
            ->get();
    }

    public function historyNote(BusinessAction $action): string
    {
        return match (true) {
            $action->status === 'approved' => config('services.profile_optimization.public_write_enabled', false)
                ? __('You approved this. It is waiting to be sent to Google.')
                : __('You approved this. Automatic publishing is not available yet, so nothing has changed on Google.'),
            $action->status === 'declined' => __('You declined this. Nothing was sent to Google.'),
            $action->status === 'applying' => __('I am sending this to Google. It is not confirmed yet.'),
            $action->failure_code === 'stale_proposal' => __('Not applied: the value on Google changed after this was prepared.'),
            $action->failure_code === 'reconciliation_required' => __('I could not confirm the result. Please check your Google profile before approving this again.'),
            $action->failure_code === 'authorization_revoked' => __('Not applied: the person who approved it can no longer manage this location.'),
            $action->status === 'failed' => __('Not applied. No change is confirmed on Google.'),
            $action->failure_code === null => __('You asked for changes. Nothing was sent to Google.'),
            default => __('Not applied. I need a fresh approval.'),
        };
    }

    /**
     * Service decisions recorded from the connected audit. These are the
     * authoritative yes/no/deferred answers and stay visible after a refresh.
     */
    public function serviceDecisions(): Collection
    {
        return GrowthOpportunityDecision::query()
            ->where('tenant_id', $this->location()->tenant_id)
            ->where('location_id', $this->location()->getKey())
            ->where('subject_type', 'service')
            ->whereNull('superseded_at')
            ->latest('decided_at')
            ->limit(8)
            ->get();
    }

    public function monitoringScan(): ?ProfileGuardScan
    {
        return $this->location()->profileGuardScans()->latest('finished_at')->first();
    }

    public function executionLabel(?string $status): string
    {
        return match ($status) {
            'applied_verified' => __('Applied and verified on Google'),
            'submitted_awaiting_google_review' => __('Submitted and awaiting Google review'),
            'applied_verified_simulated' => __('Verified in a simulated run (not a live Google change)'),
            'queued' => __('Queued and waiting to be sent'),
            'verification_pending' => __('Waiting to be confirmed on Google'),
            'unknown_outcome' => __('The provider outcome is unknown and needs checking'),
            'manual_handoff_required' => __('Approved for manual completion in Google'),
            'cancelled' => __('Cancelled before execution'),
            'failed' => __('Failed'),
            default => __('In progress'),
        };
    }

    public function simulationAvailable(): bool
    {
        return app(SimulatedExecutionGuard::class)->isDevelopmentDeployment()
            && app(SimulatedExecutionGuard::class)->isIsolatedSimulation($this->location());
    }

    public function executeSimulated(int $actionId): void
    {
        $location = $this->location();
        abort_unless($this->canManageLocation($location), 403);
        abort_unless($this->simulationAvailable(), 403);
        $action = $location->businessActions()->find($actionId);

        if ($action === null || $action->status !== 'approved') {
            Notification::make()
                ->title(__('I can only run an approved change in this simulation.'))
                ->danger()
                ->send();

            return;
        }

        try {
            app(ProfileChangeExecutionService::class)->executeSimulated($action);
        } catch (\Throwable $exception) {
            Notification::make()
                ->title(__('The simulated run could not complete.'))
                ->body(mb_substr($exception->getMessage(), 0, 300))
                ->danger()
                ->send();

            return;
        }

        Notification::make()
            ->title(__('Simulated execution finished and the read-back matched. Google was not changed.'))
            ->success()
            ->send();
    }

    public function cards(): Collection
    {
        return app(ProfileOpportunityService::class)->cards($this->location());
    }

    /**
     * Qualified growth opportunities that can become a concrete profile action.
     *
     * @return Collection<int, GrowthOpportunity>
     */
    public function actionOpportunities(): Collection
    {
        return app(GrowthActionBridge::class)->actionable($this->location());
    }

    public function prepareService(int $opportunityId): void
    {
        $location = $this->location();
        abort_unless($this->canManageLocation($location), 403);
        $opportunity = $this->actionOpportunities()->firstWhere('id', $opportunityId);

        if (! $opportunity instanceof GrowthOpportunity) {
            Notification::make()->title(__('That opportunity is no longer available.'))->danger()->send();

            return;
        }

        try {
            app(GrowthActionBridge::class)->prepareService($location, auth()->user(), $opportunity);
        } catch (\Throwable $exception) {
            Notification::make()
                ->title(__("I couldn't prepare that improvement."))
                ->body(mb_substr($exception->getMessage(), 0, 300))
                ->danger()
                ->send();

            return;
        }

        Notification::make()->title(__('I prepared the exact service change. Please review and approve it below.'))->success()->send();
    }

    public function opportunityCategoryLabel(string $category): string
    {
        return match ($category) {
            'market' => __('Market opportunity'),
            'confirmation' => __('Needs your answer'),
            'measurement' => __('Needs measurement'),
            'profile_completeness' => __('Profile completeness'),
            'monitoring' => __('Monitoring'),
            'integrity' => __('Data integrity'),
            default => __('Opportunity'),
        };
    }

    public function opportunityLifecycleLabel(GrowthOpportunity $opportunity): string
    {
        return match ($opportunity->lifecycle_state) {
            'confirmed' => __('Ready to prepare'),
            'deferred' => __('Ask again later'),
            'declined' => __('Declined'),
            default => $this->opportunityCategoryLabel((string) $opportunity->opportunity_category),
        };
    }

    /**
     * Human-readable evidence coverage for an opportunity. Older rows may not
     * carry an explicit coverage value; in that case the applicable scoring
     * weight is used instead, and a genuinely unknown value renders as null
     * rather than a misleading 0%.
     */
    public function evidenceCoverageLabel(GrowthOpportunity $opportunity): ?string
    {
        $coverage = $opportunity->evidence_coverage;

        if ($coverage === null) {
            $coverage = data_get($opportunity->score_breakdown, 'applicable_weight');
        }

        if (! is_numeric($coverage)) {
            return null;
        }

        return (int) round((float) $coverage * 100).'% evidence';
    }

    /**
     * @return array<string, string>
     */
    public function attributeOptions(string $area): array
    {
        $service = app(ProfileOpportunityService::class);

        return $service->attributeOptions($service->snapshot($this->location()), $area === 'accessibility');
    }

    public function edit(string $area): void
    {
        abort_unless(isset(ProfileOpportunityService::AREAS[$area]), 404);
        $this->resetValidation();
        $this->editing = $area;
        $this->photo = null;
        $card = $this->cards()->firstWhere('key', $area);
        $service = app(ProfileOpportunityService::class);
        // Start from the full proposed or current value: nothing is retyped, and
        // a form that replaces the whole value cannot drop what was left out.
        $this->input = in_array($area, ['description', 'primary_category', 'additional_categories', 'services', 'phone', 'website', 'products', 'service_area'], true)
            ? ['text' => implode("\n", $card['proposed'] ?: $card['current'])]
            : ['text' => ''];

        if ($area === 'address') {
            $action = $card['action_id'] === null || ! in_array($card['state'], ['ready_for_approval', 'approved', 'reconfirm'], true) ? null : $this->location()->businessActions()->find($card['action_id']);
            $address = (array) ($action?->proposed_value ?? $service->currentValue('address', $service->snapshot($this->location())));
            $this->input = [
                'text' => implode("\n", (array) ($address['addressLines'] ?? [])),
                'locality' => (string) ($address['locality'] ?? ''),
                'administrative_area' => (string) ($address['administrativeArea'] ?? ''),
                'postal_code' => (string) ($address['postalCode'] ?? ''),
            ];
        }

        $this->categoryChoices = $this->categoryChoicesFor($area);
        $this->syncCategoryInput();

        foreach ($card['periods'] as $period) {
            $formatter = app(ProfileValueFormatter::class);
            $close = $formatter->time($period['closeTime'] ?? null);
            $this->input['hours'][$period['openDay']] = [
                'open' => $formatter->time($period['openTime'] ?? null),
                'close' => $close === '24:00' ? '00:00' : $close,
            ];
        }
    }

    /**
     * Existing category selections use the same canonical resolver and localized
     * label as the Categories table, so the table and the editor never disagree.
     * The canonical Google identity stays the key; the label is display only.
     *
     * @return array<string, string>
     */
    private function categoryChoicesFor(string $area): array
    {
        $location = $this->location();
        $resolved = app(BusinessCategoryResolver::class)->resolve($location);
        $choices = [];

        if ($area === 'primary_category') {
            $identity = $resolved['primary'] ?? null;
            if ($identity !== null) {
                $id = (string) ($identity['canonical_id'] ?? '');
                $label = (string) ($identity['localized_label'] ?? $identity['original_label'] ?? '');
                if ($id !== '' && $label === '') {
                    $label = Str::afterLast($id, ':');
                }
                if ($id !== '') {
                    $choices[$id] = $label;
                }
            }
        } elseif ($area === 'additional_categories') {
            foreach ((array) ($resolved['additional'] ?? []) as $identity) {
                $id = (string) ($identity['canonical_id'] ?? '');
                $label = (string) ($identity['localized_label'] ?? $identity['original_label'] ?? '');
                if ($id !== '' && $label === '') {
                    $label = Str::afterLast($id, ':');
                }
                if ($id !== '') {
                    $choices[$id] = $label;
                }
            }
        }

        if ($choices !== []) {
            return $choices;
        }

        // No canonical identity could be resolved; keep the raw connected value.
        $snapshot = app(ProfileOpportunityService::class)->snapshot($location);
        if ($snapshot === null) {
            return [];
        }
        if ($area === 'primary_category') {
            $category = app(ProfileOpportunityService::class)->currentValue('primary_category', $snapshot);
            if (is_array($category)) {
                $choices[(string) data_get($category, 'name')] = (string) (data_get($category, 'displayName') ?: data_get($category, 'name'));
            }
        } elseif ($area === 'additional_categories') {
            foreach ((array) app(ProfileOpportunityService::class)->currentValue('additional_categories', $snapshot) as $category) {
                if (is_array($category)) {
                    $choices[(string) data_get($category, 'name')] = (string) (data_get($category, 'displayName') ?: data_get($category, 'name'));
                }
            }
        }

        return $choices;
    }

    public function cancelEdit(): void
    {
        $this->reset('editing', 'input', 'photo', 'categoryChoices', 'categorySearch');
        $this->resetValidation();
    }

    /**
     * Google categories the owner can choose from, localized for the business
     * market and fetched through the existing bundle.social catalogue.
     *
     * @return array<int, array{name: string, displayName: string}>
     */
    public function categoryResults(): array
    {
        $location = $this->location();
        if (! $location->isGoogleConnected() || blank($location->bundle_team_id) || trim($this->categorySearch) === '') {
            return [];
        }

        $market = app(BusinessMarketResolver::class)->resolve($location);
        try {
            $answer = app(BundleSocialClient::class)->getGoogleBusinessAvailableCategories(
                (string) $location->bundle_team_id,
                (string) ($market['country_code'] ?? 'US'),
                (string) ($market['language'] ?? 'en'),
                $this->categorySearch,
            );
        } catch (\Throwable) {
            return [];
        }

        $rows = [];
        foreach (['categories', 'items', 'data', 'results'] as $key) {
            if (is_array($answer[$key] ?? null) && $answer[$key] !== []) {
                $rows = array_values($answer[$key]);
                break;
            }
        }

        return collect($rows)
            ->filter(fn (mixed $row): bool => is_array($row) && filled(data_get($row, 'name')))
            ->map(fn (array $row): array => [
                'name' => (string) data_get($row, 'name'),
                'displayName' => (string) (data_get($row, 'displayName') ?: data_get($row, 'localizedDisplayName') ?: data_get($row, 'name')),
            ])
            ->take(12)
            ->values()
            ->all();
    }

    public function selectCategory(string $name, string $displayName): void
    {
        $this->categoryChoices = $this->editing === 'primary_category' ? [] : $this->categoryChoices;
        $this->categoryChoices[$name] = $displayName;
        $this->categorySearch = '';
        $this->syncCategoryInput();
    }

    public function removeCategory(string $name): void
    {
        unset($this->categoryChoices[$name]);
        $this->syncCategoryInput();
    }

    private function syncCategoryInput(): void
    {
        $this->input['categories'] = collect($this->categoryChoices)
            ->map(fn (string $displayName, string $name): array => ['name' => $name, 'displayName' => $displayName])
            ->values()
            ->all();
    }

    public function draftDescription(): void
    {
        abort_unless($this->canManageLocation($this->location()), 403);
        $snapshot = app(ProfileOpportunityService::class)->snapshot($this->location());
        $drafter = app(ProfileDescriptionDrafter::class);
        $notes = (string) ($this->input['text'] ?? '');

        if ($snapshot !== null && ! $drafter->hasEnoughFacts($snapshot, $notes)) {
            $this->addError('proposal', __('Write a few words in the box about what you offer and what makes you different, then press “Draft it for me” again.'));

            return;
        }

        $this->resetValidation();
        $text = $snapshot === null ? null : $drafter->draft($snapshot, $notes);

        if ($text === null) {
            $this->addError('proposal', __("I couldn't write a reliable draft just now. You can type your own."));

            return;
        }

        $this->input['text'] = $text;
    }

    public function saveProposal(): void
    {
        abort_if($this->editing === null, 404);

        if (ProfileOpportunityService::AREAS[$this->editing]['action'] === null) {
            app(ProfileProposalService::class)->saveOwnerList($this->location(), auth()->user(), $this->editing, (string) ($this->input['text'] ?? ''));
            $this->cancelEdit();
            Notification::make()->title(__('I saved your list, ready for you to add in Google.'))->success()->send();

            return;
        }

        if (in_array($this->editing, ['primary_category', 'additional_categories'], true)) {
            $this->syncCategoryInput();
        }

        app(ProfileProposalService::class)->propose($this->location(), auth()->user(), $this->editing, $this->input, $this->photo);
        $this->cancelEdit();
        Notification::make()->title(__('I prepared the exact change. Please check it, then approve.'))->success()->send();
    }

    public function approve(int $actionId, string $fingerprint): void
    {
        $action = app(ProfileProposalService::class)->approve($this->location(), auth()->user(), $actionId, $fingerprint);

        if ($action->status !== 'approved') {
            Notification::make()->title(__('I could not record the approval.'))->body((string) $action->failure_message)->danger()->send();

            return;
        }

        Notification::make()
            ->title(config('services.profile_optimization.public_write_enabled', false)
                ? __('Approved. I am sending it to Google and will check the result.')
                : __('Approved. Publishing is switched off, so nothing has changed on Google.'))
            ->success()
            ->send();
    }

    public function decline(int $actionId): void
    {
        app(ProfileProposalService::class)->decline($this->location(), auth()->user(), $actionId);
        Notification::make()->title(__('Declined. Nothing will be sent to Google.'))->success()->send();
    }

    public function selectedLocation(): Location
    {
        return $this->location();
    }

    public function canManageLocation(Location $location): bool
    {
        return app(LocationAccessService::class)->canManage(auth()->user(), $location);
    }

    public function retryAudit(): void
    {
        $location = $this->location();
        abort_unless(app(LocationAccessService::class)->canManage(auth()->user(), $location), 403);

        try {
            app(ProfileOptimizationService::class)->requestAudit($location, 'manual');
        } catch (\Throwable) {
            Notification::make()
                ->title(__("I couldn't start the profile review yet."))
                ->body(__('Please try again in a moment.'))
                ->danger()
                ->send();

            return;
        }

        Notification::make()->title(__("I'm reviewing your Google profile again."))->success()->send();
    }

    /** Loaded and authorized once per request; Livewire does not carry it between requests. */
    private ?Location $resolved = null;

    private function location(): Location
    {
        if ($this->resolved !== null) {
            return $this->resolved;
        }
        $tenant = Filament::getTenant();
        abort_if($tenant === null, 404);
        $location = $tenant->locations()->findOrFail($this->locationId);
        abort_unless(app(LocationAccessService::class)->canAccess(auth()->user(), $location), 403);

        return $this->resolved = $location;
    }
}
