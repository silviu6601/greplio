<?php

namespace App\Filament\Dashboard\Pages;

use App\Models\GrowthOpportunity;
use App\Models\Location;
use App\Models\WeeklyManagerCycle;
use App\Services\ContinuousIntelligence\ContinuousIntelligenceService;
use App\Services\LocationAccessService;
use App\Services\ProfileOptimization\GrowthActionBridge;
use App\Services\ProfileOptimization\ProfileOptimizationException;
use App\Services\WeeklyManager\WeeklyManagerService;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Collection;

class WeeklySummary extends Page
{
    protected string $view = 'filament.dashboard.pages.weekly-summary';

    protected static ?string $slug = 'locations/{location}/weekly';

    public int $locationId = 0;

    public static function shouldRegisterNavigation(): bool
    {
        return false;
    }

    public function mount(int|string|null $location = null): void
    {
        $this->locationId = (int) $location;
    }

    public function getTitle(): string
    {
        return $this->hasIntelligence() ? __('Your AI Manager') : __('Weekly summary');
    }

    public function getSubheading(): ?string
    {
        return $this->hasIntelligence()
            ? __(':location: what I recommend to help you attract more customers, what I have prepared and what needs your answer.', ['location' => $this->location()->name])
            : __('What Greplio checked, prepared and still needs from you this week.');
    }

    /**
     * @return Collection<int, WeeklyManagerCycle>
     */
    public function cycles(): Collection
    {
        // One summary per week: a second run the same week is not another week of history.
        return $this->location()->weeklyManagerCycles()->latest('finished_at')->limit(60)->get()
            ->unique(fn (WeeklyManagerCycle $cycle): string => (string) ($cycle->summary['period_start'] ?? $cycle->period_key))->take(12)->values();
    }

    public function runCycle(): void
    {
        $location = $this->location();
        abort_unless(app(LocationAccessService::class)->canManage(auth()->user(), $location), 403);
        app(WeeklyManagerService::class)->run($location, 'manual');
        Notification::make()->title(__('This week’s summary is ready.'))->success()->send();
    }

    public function hasIntelligence(): bool
    {
        return app(ContinuousIntelligenceService::class)->sourceReport($this->location()) !== null;
    }

    /** @return ?array<string, mixed> the newest check's result */
    public function intelligence(): ?array
    {
        return $this->location()->weeklyManagerCycles()->whereNotNull('summary->intelligence')->latest('updated_at')->latest('id')->first()?->summary['intelligence'];
    }

    /** @return Collection<int, array{model: GrowthOpportunity, prepared: ?array, status: array}> */
    public function growthOpportunities(): Collection
    {
        $location = $this->location();
        $service = app(ContinuousIntelligenceService::class);

        return $service->opportunities($location)->map(fn (GrowthOpportunity $row): array => [
            'model' => $row,
            'prepared' => $service->prepared($location, $row),
            'status' => $service->status($location, $row),
        ])->toBase();
    }

    public function monitoringPaused(): bool
    {
        return app(ContinuousIntelligenceService::class)->paused($this->location());
    }

    public function togglePause(): void
    {
        $service = app(ContinuousIntelligenceService::class);
        $location = $this->location();
        $service->setPaused($location, auth()->user(), ! $service->paused($location));
    }

    public function answer(int $opportunityId, string $decision): void
    {
        app(ContinuousIntelligenceService::class)->answer($this->location(), auth()->user(), $opportunityId, $decision);
        app(WeeklyManagerService::class)->run($this->location(), 'manual');
        Notification::make()->title(__('Thank you. Your answer is saved.'))->success()->send();
    }

    /** Hands a confirmed service to the existing profile-change approval flow. */
    public function prepareChange(int $opportunityId): void
    {
        $location = $this->location();
        $opportunity = app(ContinuousIntelligenceService::class)->opportunities($location)->firstWhere('id', $opportunityId) ?? abort(404);

        try {
            app(GrowthActionBridge::class)->prepareService($location, auth()->user(), $opportunity);
            Notification::make()->title(__('The profile change is waiting in your approvals.'))->success()->send();
        } catch (ProfileOptimizationException $exception) {
            Notification::make()->title($exception->getMessage())->warning()->send();
        }
    }

    public function decide(int $opportunityId, bool $approve): void
    {
        app(ContinuousIntelligenceService::class)->decide($this->location(), auth()->user(), $opportunityId, $approve);
        Notification::make()->title($approve ? __('Approved. Nothing has been published to Google.') : __('Declined.'))->success()->send();
    }

    public function selectedLocation(): Location
    {
        return $this->location();
    }

    public function canManage(Location $location): bool
    {
        return app(LocationAccessService::class)->canManage(auth()->user(), $location);
    }

    private function location(): Location
    {
        $tenant = Filament::getTenant();
        abort_if($tenant === null, 404);
        $location = $tenant->locations()->findOrFail($this->locationId);
        abort_unless(app(LocationAccessService::class)->canAccess(auth()->user(), $location), 403);

        return $location;
    }
}
