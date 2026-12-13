<?php

namespace App\Filament\Admin\Pages;

use App\Models\ProspectContact;
use App\Models\ProspectReport;
use App\Models\ProspectSearch;
use App\Services\Prospects\ProspectIntelligenceException;
use App\Services\Prospects\ProspectOutreachService;
use App\Services\Prospects\ProspectReportAccessService;
use App\Services\Prospects\ProspectReportService;
use App\Services\Prospects\PublicProspectDiscoveryService;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Collection;

class ProspectDesk extends Page
{
    protected string $view = 'filament.admin.pages.prospect-desk';

    protected static ?string $navigationLabel = 'Prospect Desk';

    protected static ?int $navigationSort = 3;

    public string $query = '';

    public string $city = '';

    public string $mapsUrl = '';

    public ?string $searchUuid = null;

    public static function getNavigationGroup(): ?string
    {
        return __('Growth');
    }

    public static function canAccess(): bool
    {
        return (bool) auth()->user()?->isAdmin();
    }

    public function getSubheading(): ?string
    {
        return __('Analyze one exact public listing at a time. Drafts only; outreach is never sent automatically.');
    }

    public function search(PublicProspectDiscoveryService $discovery): void
    {
        $this->authorizeAdmin();
        $validated = $this->validate([
            'query' => ['nullable', 'string', 'max:200'],
            'city' => ['nullable', 'string', 'max:120'],
            'mapsUrl' => ['nullable', 'url:http,https', 'max:2000'],
        ]);

        try {
            $search = $discovery->search(
                $validated['query'] ?? null,
                $validated['city'] ?? null,
                filled($validated['mapsUrl'] ?? null) ? $validated['mapsUrl'] : null,
            );
            $this->searchUuid = $search->uuid;
        } catch (ProspectIntelligenceException $exception) {
            Notification::make()->title(__('Public analysis unavailable'))->body($exception->getMessage())->danger()->send();
        }
    }

    public function generate(string $listingKey, ProspectReportService $reports): void
    {
        $this->authorizeAdmin();
        $search = $this->currentSearch();

        try {
            $report = $reports->queue($search, $listingKey);
            Notification::make()->title(__('Prospect analysis queued'))->body($report->business_name)->success()->send();
        } catch (ProspectIntelligenceException $exception) {
            Notification::make()->title(__('Analysis could not start'))->body($exception->getMessage())->danger()->send();
        }
    }

    public function openReport(int $reportId, ProspectReportAccessService $access): void
    {
        $this->authorizeAdmin();
        $report = ProspectReport::query()->findOrFail($reportId);

        if (! $report->isPubliclyAvailable()) {
            Notification::make()->title(__('Report unavailable'))->body(__('Generate a completed, current report first.'))->warning()->send();

            return;
        }

        $token = $access->issueToken($report);
        $this->redirect(route('prospect-reports.show', ['token' => $token]));
    }

    public function createOutreach(int $reportId, ProspectOutreachService $outreach): void
    {
        $this->authorizeAdmin();
        $report = ProspectReport::query()->findOrFail($reportId);

        try {
            $outreach->draft($report, auth()->user());
            Notification::make()->title(__('Outreach draft created'))->success()->send();
        } catch (ProspectIntelligenceException $exception) {
            Notification::make()->title(__('Draft could not be created'))->body($exception->getMessage())->danger()->send();
        }
    }

    public function revoke(int $reportId, ProspectReportAccessService $access): void
    {
        $this->authorizeAdmin();
        $access->revoke(ProspectReport::query()->findOrFail($reportId));
        Notification::make()->title(__('Report link revoked'))->success()->send();
    }

    public function suppress(string $email): void
    {
        $this->authorizeAdmin();
        ProspectContact::query()->where('email', mb_strtolower(trim($email)))->update([
            'suppressed' => true,
            'marketing_consent' => false,
            'suppressed_at' => now(),
            'updated_at' => now(),
        ]);
        Notification::make()->title(__('Contact suppressed'))->success()->send();
    }

    /**
     * @return Collection<int, ProspectReport>
     */
    public function reports(): Collection
    {
        // Sort ids first: full report rows overflow the database sort buffer.
        $ids = ProspectReport::query()->latest()->latest('id')->limit(50)->pluck('id');

        return ProspectReport::query()
            ->with(['search', 'outreachDrafts' => fn ($query) => $query->latest()])
            ->findMany($ids)
            ->sortBy(fn (ProspectReport $report): int => (int) $ids->search($report->getKey()))
            ->values();
    }

    public function currentSearch(): ProspectSearch
    {
        return $this->searchUuid
            ? ProspectSearch::query()->where('uuid', $this->searchUuid)->firstOrFail()
            : abort(422, 'Search first.');
    }

    private function authorizeAdmin(): void
    {
        abort_unless(auth()->user()?->isAdmin(), 403);
    }
}
