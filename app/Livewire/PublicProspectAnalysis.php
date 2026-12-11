<?php

namespace App\Livewire;

use App\Models\ProspectEvent;
use App\Models\ProspectReport;
use App\Models\ProspectSearch;
use App\Services\Prospects\ProspectAccessService;
use App\Services\Prospects\ProspectAnonymousSessionService;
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

    public function search(PublicProspectDiscoveryService $discovery): void
    {
        $this->ensureAccess();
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

        if (in_array($report?->status, ['completed', 'completed_partial'], true) && $this->shareUrl === null) {
            $token = $access->issueToken($report);
            $this->shareUrl = route('prospect-reports.show', ['token' => $token]);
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
            'placesApiKey' => config('services.google.maps_browser_key'),
            'placesEnabled' => filled(config('services.google.maps_browser_key')),
        ]);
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
