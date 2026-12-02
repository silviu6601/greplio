<?php

namespace App\Livewire;

use App\Models\ProspectEvent;
use App\Models\ProspectReport;
use App\Models\ProspectSearch;
use App\Services\Prospects\ProspectIntelligenceException;
use App\Services\Prospects\ProspectReportAccessService;
use App\Services\Prospects\ProspectReportService;
use App\Services\Prospects\PublicProspectDiscoveryService;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Component;

class PublicProspectAnalysis extends Component
{
    public string $query = '';

    public string $city = '';

    public string $mapsUrl = '';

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
        $this->resetAnalysis();
        $validated = $this->validate([
            'query' => ['nullable', 'string', 'max:200'],
            'city' => ['nullable', 'string', 'max:120'],
            'mapsUrl' => ['nullable', 'url:http,https', 'max:2000'],
        ]);
        $rateKey = 'public-prospect-search:'.hash('sha256', (string) request()->ip());

        if (! RateLimiter::attempt($rateKey, 6, fn (): bool => true, 60)) {
            $this->addError('search', 'Too many searches. Please wait a minute and try again.');

            return;
        }

        try {
            $search = $discovery->search(
                $validated['query'] ?? null,
                $validated['city'] ?? null,
                filled($validated['mapsUrl'] ?? null) ? $validated['mapsUrl'] : null,
            );
            $this->searchUuid = $search->uuid;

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
        $search = $this->currentSearch();

        try {
            $report = $reports->queue($search, $listingKey);
            $this->listingKey = $listingKey;
            $this->reportId = $report->getKey();

            if ($report->refresh()->status === 'completed') {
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
        $report = $this->report();

        if ($report?->status === 'completed' && $this->shareUrl === null) {
            $token = $access->issueToken($report);
            $this->shareUrl = route('prospect-reports.show', ['token' => $token]);
        }
    }

    public function saveContact(ProspectReportAccessService $access): void
    {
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
            'publicEnabled' => (bool) config('services.prospect_intelligence.public_enabled', false)
                && (bool) config('services.prospect_intelligence.rights_confirmed', false)
                && (float) config('services.prospect_intelligence.daily_cost_limit_usd', 0) > 0,
        ]);
    }

    private function searchModel(): ?ProspectSearch
    {
        return $this->searchUuid
            ? ProspectSearch::query()->where('uuid', $this->searchUuid)->first()
            : null;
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
        return $this->reportId ? ProspectReport::query()->whereKey($this->reportId)->first() : null;
    }

    private function completedReport(): ProspectReport
    {
        $report = $this->report();

        if (! $report instanceof ProspectReport || $report->status !== 'completed') {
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
}
