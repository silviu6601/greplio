<?php

namespace App\Filament\Admin\Pages;

use App\Models\ProfileAudit;
use App\Models\ProfileCapabilityChange;
use App\Models\ProspectReport;
use App\Services\ProfileAudit\ProfileCapabilityDriftService;
use App\Services\ProfileAudit\ProfileCapabilityRegistry;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Collection;

class ProfileAudits extends Page
{
    protected string $view = 'filament.admin.pages.profile-audits';

    protected static ?string $navigationLabel = 'Comprehensive Audit';

    protected static ?int $navigationSort = 6;

    public static function getNavigationGroup(): ?string
    {
        return __('AI');
    }

    public static function canAccess(): bool
    {
        return (bool) auth()->user()?->isAdmin();
    }

    public function getSubheading(): ?string
    {
        return __('Capability coverage, evidence, market reports, research candidates and safe audit operations.');
    }

    /**
     * @return array<string, mixed>
     */
    public function registrySummary(): array
    {
        $definitions = app(ProfileCapabilityRegistry::class)->definitionsFor([], 'connected');

        return [
            'version' => app(ProfileCapabilityRegistry::class)->version(),
            'definitions' => count($definitions),
            'sections' => collect($definitions)->pluck('section')->unique()->sort()->values()->all(),
            'deprecated' => collect($definitions)->where('status', 'deprecated')->count(),
        ];
    }

    /**
     * @return Collection<int, ProfileAudit>
     */
    public function audits(): Collection
    {
        return ProfileAudit::query()
            ->with('location.tenant')
            ->latest()
            ->limit(30)
            ->get();
    }

    /**
     * @return Collection<int, ProspectReport>
     */
    public function publicReports(): Collection
    {
        // Sort ids first: full report rows overflow the database sort buffer.
        $ids = ProspectReport::query()->whereNotNull('coverage_summary')->latest()->latest('id')->limit(20)->pluck('id');

        return ProspectReport::query()
            ->findMany($ids)
            ->sortBy(fn (ProspectReport $report): int => (int) $ids->search($report->getKey()))
            ->values();
    }

    /**
     * @return Collection<int, ProfileCapabilityChange>
     */
    public function capabilityChanges(): Collection
    {
        return ProfileCapabilityChange::query()
            ->with('reviewer')
            ->latest()
            ->limit(50)
            ->get();
    }

    public function validateCandidate(int $changeId, ProfileCapabilityDriftService $drift): void
    {
        $this->authorizeAdmin();
        $drift->validate(
            ProfileCapabilityChange::query()->findOrFail($changeId),
            auth()->user(),
        );
        Notification::make()->title(__('Capability change validated'))->success()->send();
    }

    public function approveCandidate(int $changeId, ProfileCapabilityDriftService $drift): void
    {
        $this->authorizeAdmin();
        $drift->approve(
            ProfileCapabilityChange::query()->findOrFail($changeId),
            auth()->user(),
            'Approved for the next registry or adapter release.',
        );
        Notification::make()->title(__('Capability change approved'))->success()->send();
    }

    public function rejectCandidate(int $changeId, ProfileCapabilityDriftService $drift): void
    {
        $this->authorizeAdmin();
        $drift->reject(
            ProfileCapabilityChange::query()->findOrFail($changeId),
            auth()->user(),
            'Rejected after administrative review.',
        );
        Notification::make()->title(__('Capability change rejected'))->success()->send();
    }

    private function authorizeAdmin(): void
    {
        abort_unless(auth()->user()?->isAdmin(), 403);
    }
}
