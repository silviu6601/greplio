<?php

namespace App\Filament\Admin\Pages;

use App\Models\ProspectAdminAudit;
use App\Models\ProspectBudgetReservation;
use App\Models\ProspectRightsReview;
use App\Models\ProspectUsageDay;
use App\Models\ProviderCostEvent;
use App\Models\ProviderPurchase;
use App\Services\Prospects\ProspectSettingsService;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class ProspectIntelligenceSettings extends Page
{
    protected string $view = 'filament.admin.pages.prospect-intelligence-settings';

    protected static ?string $navigationLabel = 'Prospect Intelligence';

    protected static ?int $navigationSort = 4;

    public bool $publicEnabled = false;

    public bool $rightsConfirmed = false;

    public bool $aiEnabled = false;

    public bool $paused = false;

    public float $dailyLimit = 0;

    public float $totalLimit = 0;

    public int $reportTtlDays = 14;

    public int $retentionDays = 30;

    public string $accessMode = 'dev_code';

    public string $accessCode = '';

    public string $reviewSources = '';

    public string $coveredUses = '';

    public string $exclusions = '';

    public string $retentionNotes = '';

    public string $unresolvedQuestions = '';

    public bool $confirmRightsReview = false;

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
        return __('Environment-scoped rights, access, budget, spending and report-retention controls.');
    }

    public function mount(ProspectSettingsService $settings): void
    {
        $this->publicEnabled = $settings->publicEnabled();
        $this->rightsConfirmed = $settings->rightsConfirmed();
        $this->aiEnabled = $settings->aiEnabled();
        $this->paused = $settings->paused();
        $this->dailyLimit = $settings->dailyLimit();
        $this->totalLimit = $settings->totalLimit();
        $this->reportTtlDays = $settings->reportTtlDays();
        $this->retentionDays = $settings->retentionDays();
        $this->accessMode = $settings->accessMode() === 'public' ? 'public' : 'dev_code';
    }

    public function save(ProspectSettingsService $settings): void
    {
        $this->authorizeAdmin();
        $validated = $this->validate([
            'publicEnabled' => ['boolean'],
            'rightsConfirmed' => ['boolean'],
            'aiEnabled' => ['boolean'],
            'paused' => ['boolean'],
            'dailyLimit' => ['numeric', 'min:0', 'max:1000'],
            'totalLimit' => ['numeric', 'min:0', 'max:10000'],
            'reportTtlDays' => ['integer', 'min:1', 'max:90'],
            'retentionDays' => ['integer', 'min:1', 'max:30'],
            'accessMode' => ['in:public,dev_code'],
            'accessCode' => ['nullable', 'string', 'min:12', 'max:200'],
        ]);

        if (($validated['publicEnabled'] || $validated['rightsConfirmed'])
            && ! $this->confirmRightsReview) {
            throw ValidationException::withMessages([
                'confirmRightsReview' => __('Record and confirm the environment-specific rights review before enabling rights or public access.'),
            ]);
        }

        if ($validated['accessMode'] === 'dev_code' && $this->accessCode === '' && ! $settings->accessCode()) {
            throw ValidationException::withMessages([
                'accessCode' => __('A DEV access code is required when DEV-code access is selected.'),
            ]);
        }

        if ($this->confirmRightsReview) {
            $this->recordRightsReview($settings);
        }

        $settings->update([
            'public_enabled' => $validated['publicEnabled'],
            'rights_confirmed' => $validated['rightsConfirmed'],
            'ai_enabled' => $validated['aiEnabled'],
            'paused' => $validated['paused'],
            'daily_cost_limit_usd' => $validated['dailyLimit'],
            'total_cost_limit_usd' => $validated['totalLimit'],
            'report_ttl_days' => $validated['reportTtlDays'],
            'provider_content_retention_days' => min(30, $validated['retentionDays']),
            'access_mode' => $validated['accessMode'],
            'access_code' => $this->accessCode,
        ], auth()->user());
        $this->accessCode = '';
        Notification::make()->title(__('Prospect Intelligence settings saved'))->success()->send();
    }

    /**
     * @return array<string, mixed>
     */
    public function spending(): array
    {
        return [
            'provider_spent' => (float) ProviderCostEvent::query()
                ->whereIn('provider', ['dataforseo'])
                ->where('operation', 'prospect_analysis')
                ->sum('amount_usd'),
            'ai_spent' => (float) ProviderCostEvent::query()
                ->where('provider', 'greplio_ai')
                ->where('operation', 'prospect_analysis')
                ->sum('amount_usd'),
            'reserved' => (float) ProspectBudgetReservation::query()->where('status', 'reserved')->sum('reserved_usd'),
            'today' => (float) ProspectUsageDay::query()->where('usage_date', today()->toDateString())->sum('spent_usd'),
            'total' => (float) ProspectUsageDay::query()->sum('spent_usd'),
        ];
    }

    /**
     * Chargeable requests of the last 30 days, estimated and as the provider charged them.
     *
     * @return Collection<int, object>
     */
    public function purchases(): Collection
    {
        return ProviderPurchase::query()->where('created_at', '>=', now()->subDays(30))
            ->selectRaw('environment, endpoint, status, count(*) as requests, sum(estimated_usd) as estimated, sum(cost_usd) as actual')
            ->groupBy('environment', 'endpoint', 'status')->orderByDesc('actual')->get();
    }

    /**
     * @return Collection<int, ProspectAdminAudit>
     */
    public function recentAudits(): Collection
    {
        return ProspectAdminAudit::query()
            ->with('actor')
            ->latest('id')
            ->limit(20)
            ->get();
    }

    /**
     * @return Collection<int, ProspectRightsReview>
     */
    public function rightsReviews(): Collection
    {
        return ProspectRightsReview::query()->latest('reviewed_at')->limit(10)->get();
    }

    private function recordRightsReview(ProspectSettingsService $settings): void
    {
        if ($this->reviewSources === '' || $this->coveredUses === '' || $this->retentionNotes === '') {
            throw ValidationException::withMessages([
                'reviewSources' => __('Sources, covered uses and retention/attribution notes are required for a rights review.'),
            ]);
        }

        $settings->recordRightsReview(
            auth()->user(),
            preg_split('/[\r\n,]+/', $this->reviewSources) ?: [],
            preg_split('/[\r\n,]+/', $this->coveredUses) ?: [],
            preg_split('/[\r\n,]+/', $this->exclusions) ?: [],
            $this->retentionNotes,
            $this->unresolvedQuestions,
            $this->rightsConfirmed,
        );
    }

    private function authorizeAdmin(): void
    {
        abort_unless(auth()->user()?->isAdmin(), 403);
    }
}
