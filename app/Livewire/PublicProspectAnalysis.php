<?php

namespace App\Livewire;

use App\Jobs\DiscoverSearchFocusJob;
use App\Models\ProspectAuditDraft;
use App\Models\ProspectEvent;
use App\Models\ProspectReport;
use App\Models\ProspectSearch;
use App\Services\Prospects\ProspectAccessService;
use App\Services\Prospects\ProspectAnonymousSessionService;
use App\Services\Prospects\ProspectAuditDraftService;
use App\Services\Prospects\ProspectIntelligenceException;
use App\Services\Prospects\ProspectReportAccessService;
use App\Services\Prospects\ProspectReportService;
use App\Services\Prospects\PublicProspectDiscoveryService;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Component;

class PublicProspectAnalysis extends Component
{
    public string $query = '';

    public string $placeId = '';

    public string $placeName = '';

    public string $placeAddress = '';

    public string $placeCity = '';

    public ?string $searchUuid = null;

    public string $listingKey = '';

    public ?int $reportId = null;

    public ?string $shareUrl = null;

    public string $email = '';

    public bool $contactConsent = false;

    public bool $marketingConsent = false;

    public bool $contactSaved = false;

    public string $feedback = '';

    public int $step = 1;

    public ?string $draftUuid = null;

    public array $focusKeywords = [];

    public ?string $geoLocality = null;

    public ?int $geoRadius = null;

    public string $newKeyword = '';

    public string $focusStatus = 'idle';

    public string $focusError = '';

    public string $analysisStatus = 'idle';

    public array $progress = [];

    public function search(PublicProspectDiscoveryService $discovery): void
    {
        $this->ensureAccess();
        $this->performSearch($discovery);
    }

    public function continueToFocus(
        PublicProspectDiscoveryService $discovery,
        ProspectAuditDraftService $drafts,
    ): void {
        $this->ensureAccess();

        if ($this->searchModel() === null || $this->searchModel()?->status !== 'completed') {
            $this->performSearch($discovery);
        }

        $search = $this->currentSearch();
        $validated = $this->validate([
            'placeId' => ['required', 'string', 'max:255'],
            'placeName' => ['nullable', 'string', 'max:200'],
            'placeAddress' => ['nullable', 'string', 'max:300'],
            'placeCity' => ['nullable', 'string', 'max:120'],
        ]);

        $draft = $drafts->open(
            $search,
            $this->resolvedListingKey($search),
            app(ProspectAnonymousSessionService::class)->id(request()),
        );
        $this->draftUuid = $draft->uuid;
        $this->listingKey = $draft->listing_key;
        $this->placeName = filled($validated['placeName'] ?? null) ? $validated['placeName'] : $draft->business_name;
        $this->placeAddress = filled($validated['placeAddress'] ?? null) ? $validated['placeAddress'] : (string) $draft->address;
        $this->placeCity = filled($validated['placeCity'] ?? null) ? $validated['placeCity'] : '';
        $this->focusStatus = 'discovering';
        $this->focusError = '';
        $this->step = 2;

        if (in_array($draft->status, ['selected', 'failed'], true)) {
            DiscoverSearchFocusJob::dispatch($draft->getKey())->onQueue('ai');
        } else {
            $this->hydrateFocus($draft->refresh());
        }
    }

    public function changeBusiness(): void
    {
        $this->resetAnalysis();
        $this->draftUuid = null;
        $this->focusKeywords = [];
        $this->focusStatus = 'idle';
        $this->focusError = '';
        $this->newKeyword = '';
        $this->analysisStatus = 'idle';
        $this->progress = [];
        $this->step = 1;
    }

    public function refreshFocus(): void
    {
        $draft = $this->draft();

        if (! $draft instanceof ProspectAuditDraft) {
            $this->focusStatus = 'failed';
            $this->focusError = 'The business selection is no longer available. Please start again.';

            return;
        }

        $this->hydrateFocus($draft);
    }

    public function retryFocus(): void
    {
        $draft = $this->draft();

        if ($draft instanceof ProspectAuditDraft && $draft->status === 'failed') {
            DiscoverSearchFocusJob::dispatch($draft->getKey())->onQueue('ai');
            $this->focusStatus = 'discovering';
            $this->focusError = '';
        }
    }

    public function toggleKeyword(int $index, ProspectAuditDraftService $drafts): void
    {
        if (! isset($this->focusKeywords[$index])) {
            return;
        }

        $this->focusKeywords[$index]['selected'] = ! (bool) ($this->focusKeywords[$index]['selected'] ?? true);
        $this->persistFocus($drafts);
    }

    public function removeKeyword(int $index, ProspectAuditDraftService $drafts): void
    {
        if (! isset($this->focusKeywords[$index])) {
            return;
        }

        array_splice($this->focusKeywords, $index, 1);
        $this->persistFocus($drafts);
    }

    public function addKeyword(ProspectAuditDraftService $drafts): void
    {
        $keyword = trim((string) $this->newKeyword);

        if ($keyword === '') {
            $this->addError('newKeyword', 'Type a search to add.');

            return;
        }

        $exists = collect($this->focusKeywords)->contains(
            fn (array $row): bool => mb_strtolower(trim((string) $row['keyword'])) === mb_strtolower($keyword),
        );

        if (! $exists) {
            $this->focusKeywords[] = [
                'keyword' => $keyword,
                'intent' => 'commercial',
                'search_volume_local' => null,
                'search_volume_national' => null,
                'demand_scope' => '',
                'provenance' => 'owner_added',
                'selected' => true,
            ];
            $this->newKeyword = '';
            $this->persistFocus($drafts);
        } else {
            $this->newKeyword = '';
        }
    }

    public function saveGeo(ProspectAuditDraftService $drafts): void
    {
        $this->persistFocus($drafts);
    }

    public function startAnalysis(
        ProspectAuditDraftService $drafts,
        ProspectReportService $reports,
    ): void {
        $this->ensureAccess();
        $draft = $this->draft();

        if (! $draft instanceof ProspectAuditDraft || ! in_array($draft->status, ['ready', 'analyzing'], true)) {
            $this->focusError = 'Search focus is not ready yet.';

            return;
        }

        $this->persistFocus($drafts);
        $draft = $draft->refresh();

        if ($draft->report_id !== null) {
            $sessionId = app(ProspectAnonymousSessionService::class)->id(request());
            $existing = ProspectReport::query()->whereKey($draft->report_id)
                ->where('anonymous_session_hash', app(ProspectAnonymousSessionService::class)->hash($sessionId))
                ->first();

            if ($existing instanceof ProspectReport && in_array($existing->status, ['queued', 'running'], true)) {
                $this->reportId = $existing->getKey();
                $this->analysisStatus = $existing->status;
                $this->step = 3;

                return;
            }
        }

        $rateKey = 'public-prospect-analysis:'.hash('sha256', (string) request()->ip());

        if (! RateLimiter::attempt($rateKey, 5, fn (): bool => true, 3600)) {
            $this->focusError = 'You can start another analysis in a little while.';

            return;
        }

        $search = $this->currentSearch();
        $report = $reports->queue(
            $search,
            $draft->listing_key,
            dispatch: true,
            reuseExisting: false,
            authorizationMode: $this->authorizationMode(),
            preliminary: $drafts->preliminaryForReport($draft),
        );
        $drafts->markAnalyzing($draft, $report->getKey());
        $this->reportId = $report->getKey();
        $this->analysisStatus = $report->status;
        $this->step = 3;

        ProspectEvent::query()->create([
            'prospect_search_id' => $search->getKey(),
            'prospect_report_id' => $report->getKey(),
            'event' => 'business_selected',
        ]);
    }

    public function selectListing(
        string $listingKey,
        ProspectReportService $reports,
        ProspectReportAccessService $access,
    ): void {
        $this->ensureAccess();
        $search = $this->currentSearch();

        try {
            $report = $reports->queue(
                $search,
                $listingKey,
                dispatch: true,
                authorizationMode: $this->authorizationMode(),
            );

            $this->listingKey = $listingKey;
            $this->reportId = $report->getKey();
            $this->analysisStatus = $report->status;

            if (in_array($report->refresh()->status, ['completed', 'completed_partial'], true)) {
                $token = $access->issueToken($report);
                $this->shareUrl = route('prospect-reports.show', ['token' => $token]);
            }

            ProspectEvent::query()->create([
                'prospect_search_id' => $search->getKey(),
                'prospect_report_id' => $report->getKey(),
                'event' => 'business_selected',
            ]);
        } catch (ProspectIntelligenceException $exception) {
            $this->addError('selection', $exception->getMessage());
        }
    }

    public function refreshReport(ProspectReportAccessService $access): void
    {
        $this->ensureAccess();
        $report = $this->report();
        $this->analysisStatus = $report?->status ?? 'idle';
        $this->progress = is_array($report?->progress) ? $report->progress : [];

        if (in_array($report?->status, ['completed', 'completed_partial'], true) && $this->shareUrl === null) {
            $token = $access->issueToken($report);
            $this->shareUrl = route('prospect-reports.show', ['token' => $token]);
        }
    }

    public function viewReport(): void
    {
        if (filled($this->shareUrl)) {
            $this->redirect($this->shareUrl);
        }
    }

    public function saveContact(ProspectReportAccessService $access): void
    {
        $this->ensureAccess();
        $report = $this->completedReport();
        $validated = $this->validate([
            'email' => ['required', 'email:rfc,dns', 'max:254'],
            'contactConsent' => ['accepted'],
            'marketingConsent' => ['boolean'],
        ]);
        $access->saveContact($report, [
            'email' => mb_strtolower($validated['email']),
            'contact_consent' => true,
            'marketing_consent' => $validated['marketingConsent'],
        ]);
        $this->contactSaved = true;
        $this->email = '';
    }

    public function saveFeedback(string $feedback, ProspectReportAccessService $access): void
    {
        $this->ensureAccess();

        if (! in_array($feedback, ['useful', 'not_useful'], true)) {
            return;
        }

        $report = $this->completedReport();
        $this->feedback = $feedback;
        ProspectEvent::query()->create([
            'prospect_search_id' => $report->prospect_search_id,
            'prospect_report_id' => $report->getKey(),
            'event' => 'report_feedback',
            'metadata' => ['value' => $feedback],
        ]);
    }

    public function render()
    {
        $search = $this->searchModel();
        $report = $this->report();

        return view('livewire.public-prospect-analysis', [
            'searchModel' => $search,
            'report' => $report,
            'draft' => $this->draft(),
            'placesApiKey' => config('services.google.maps_browser_key'),
            'placesEnabled' => filled(config('services.google.maps_browser_key')),
        ]);
    }

    private function performSearch(PublicProspectDiscoveryService $discovery): void
    {
        $this->resetAnalysis();
        $validated = $this->validate([
            'placeId' => ['required', 'string', 'max:255'],
            'placeName' => ['nullable', 'string', 'max:200'],
            'placeAddress' => ['nullable', 'string', 'max:300'],
            'placeCity' => ['nullable', 'string', 'max:120'],
        ]);
        $rateKey = 'public-prospect-search:'.hash('sha256', (string) request()->ip());

        if (! RateLimiter::attempt($rateKey, 6, fn (): bool => true, 60)) {
            $this->addError('search', 'Too many searches. Please wait a minute and try again.');

            return;
        }

        try {
            $search = $discovery->search(
                null,
                filled($validated['placeCity'] ?? null) ? $validated['placeCity'] : null,
                null,
                app(ProspectAnonymousSessionService::class)->id(request()),
                internalValidation: $this->internalValidationEnabled(),
                placeId: $validated['placeId'],
            );
            $search->forceFill([
                'source_metadata' => [
                    ...(array) $search->source_metadata,
                    'google_places_selection' => [
                        'place_id' => $validated['placeId'],
                        'name' => filled($validated['placeName'] ?? null) ? $validated['placeName'] : null,
                        'address' => filled($validated['placeAddress'] ?? null) ? $validated['placeAddress'] : null,
                        'city' => filled($validated['placeCity'] ?? null) ? $validated['placeCity'] : null,
                        'source' => 'google_places_autocomplete',
                        'observed_at' => now()->toIso8601String(),
                    ],
                ],
            ])->save();
            $this->searchUuid = $search->uuid;
            $this->query = filled($validated['placeName'] ?? null) ? $validated['placeName'] : '';

            if ($search->status !== 'completed') {
                $this->addError('search', $search->error_message ?: 'No matching public businesses were found.');
            }
        } catch (ProspectIntelligenceException $exception) {
            $this->addError('search', $exception->getMessage());
        }
    }

    private function hydrateFocus(ProspectAuditDraft $draft): void
    {
        $this->focusStatus = match ($draft->status) {
            'discovering', 'selected' => 'discovering',
            'ready' => 'ready',
            default => 'failed',
        };

        if ($draft->status === 'ready') {
            $this->focusKeywords = (array) $draft->keywords;
            $this->geoLocality = (string) data_get($draft->geo_area, 'locality', '');
            $this->geoRadius = (int) data_get($draft->geo_area, 'radius_miles', 10);
            $this->focusError = '';
        } elseif ($draft->status === 'failed') {
            $this->focusError = $draft->error_message ?: 'Search focus discovery could not be completed.';
        }
    }

    private function persistFocus(ProspectAuditDraftService $drafts): void
    {
        $draft = $this->draft();

        if (! $draft instanceof ProspectAuditDraft || $draft->status !== 'ready') {
            return;
        }

        try {
            $draft = $drafts->updateFocus($draft, $this->focusKeywords, [
                'locality' => $this->geoLocality,
                'radius_miles' => $this->geoRadius,
            ]);
            $this->hydrateFocus($draft);
        } catch (ProspectIntelligenceException $exception) {
            $this->focusError = $exception->getMessage();
        }
    }

    private function resolvedListingKey(ProspectSearch $search): string
    {
        if ($this->listingKey !== '') {
            return $this->listingKey;
        }

        $candidate = collect((array) $search->candidates)
            ->first(fn (array $row): bool => ($row['place_id'] ?? null) === $this->placeId);

        if (is_array($candidate)) {
            return (string) $candidate['key'];
        }

        $candidate = collect((array) $search->candidates)->first();

        if (! is_array($candidate)) {
            throw new ProspectIntelligenceException('listing_invalid', 'Select one of the listed public businesses.');
        }

        return (string) $candidate['key'];
    }

    private function draft(): ?ProspectAuditDraft
    {
        if (! $this->draftUuid) {
            return null;
        }

        $sessionId = app(ProspectAnonymousSessionService::class)->id(request());

        return ProspectAuditDraft::query()
            ->where('uuid', $this->draftUuid)
            ->where('anonymous_session_hash', app(ProspectAnonymousSessionService::class)->hash($sessionId))
            ->first();
    }

    private function internalValidationEnabled(): bool
    {
        return (bool) config('services.prospect_intelligence.dev_internal_validation', false);
    }

    private function authorizationMode(): string
    {
        if (! $this->internalValidationEnabled()) {
            return 'public';
        }

        return auth()->check() ? 'internal_validation' : 'public';
    }

    private function searchModel(): ?ProspectSearch
    {
        if (! $this->searchUuid) {
            return null;
        }

        $sessionId = app(ProspectAnonymousSessionService::class)->id(request());

        return ProspectSearch::query()
            ->where('uuid', $this->searchUuid)
            ->where('anonymous_session_hash', app(ProspectAnonymousSessionService::class)->hash($sessionId))
            ->first();
    }

    private function currentSearch(): ProspectSearch
    {
        $search = $this->searchModel();

        if (! $search instanceof ProspectSearch || $search->status !== 'completed') {
            throw new ProspectIntelligenceException('selection_invalid', 'Search again and select a current result.');
        }

        return $search;
    }

    private function report(): ?ProspectReport
    {
        if (! $this->reportId) {
            return null;
        }

        $sessionId = app(ProspectAnonymousSessionService::class)->id(request());

        return ProspectReport::query()
            ->whereKey($this->reportId)
            ->where('anonymous_session_hash', app(ProspectAnonymousSessionService::class)->hash($sessionId))
            ->first();
    }

    private function completedReport(): ProspectReport
    {
        $report = $this->report();

        if (! $report instanceof ProspectReport || ! in_array($report->status, ['completed', 'completed_partial'], true)) {
            throw new ProspectIntelligenceException('report_unavailable', 'The public report is not ready.');
        }

        return $report;
    }

    private function resetAnalysis(): void
    {
        $this->searchUuid = null;
        $this->listingKey = '';
        $this->reportId = null;
        $this->shareUrl = null;
        $this->contactSaved = false;
        $this->feedback = '';
        $this->resetErrorBag();
    }

    private function ensureAccess(): void
    {
        abort_unless(app(ProspectAccessService::class)->allows(request()), 403);
    }
}
