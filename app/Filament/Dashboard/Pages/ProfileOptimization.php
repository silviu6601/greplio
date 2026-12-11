<?php

namespace App\Filament\Dashboard\Pages;

use App\Models\BusinessAction;
use App\Models\BusinessGrowthPlan;
use App\Models\BusinessRequestRecipient;
use App\Models\Location;
use App\Models\ProfileAudit;
use App\Models\ProfileGuardScan;
use App\Services\BusinessManager\BusinessRequestService;
use App\Services\LocationAccessService;
use App\Services\ProfileOptimization\ProfileOptimizationService;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Collection;

class ProfileOptimization extends Page
{
    protected string $view = 'filament.dashboard.pages.profile-optimization';

    protected static ?string $slug = 'locations/{location}/profile';

    public int $locationId = 0;

    public static function shouldRegisterNavigation(): bool
    {
        return false;
    }

    public function mount(int|string|null $location = null): void
    {
        $this->locationId = (int) $location;
        $this->location();
    }

    public function getTitle(): string
    {
        return __('Profile growth plan');
    }

    public function getSubheading(): ?string
    {
        return __('What I found on Google, what needs approval and what is safe to improve.');
    }

    public function latestAudit(): ?ProfileAudit
    {
        return $this->location()->profileAudits()->latest()->first();
    }

    public function activePlan(): ?BusinessGrowthPlan
    {
        return $this->location()->businessGrowthPlans()->where('status', 'active')->latest('version')->first();
    }

    public function discoveredFacts(): Collection
    {
        return $this->location()->businessFacts()->current()->latest('observed_at')->limit(6)->get();
    }

    public function preparedActions(): Collection
    {
        return $this->actionsFor(['awaiting_approval', 'awaiting_customer', 'approved', 'applying'])
            ->filter(fn (BusinessAction $action): bool => $action->proposed_value !== null);
    }

    public function approvalActions(): Collection
    {
        return $this->actionsFor(['awaiting_approval', 'awaiting_customer']);
    }

    public function completedActions(): Collection
    {
        $plan = $this->activePlan();

        return $plan === null
            ? collect()
            : $plan->actions()
                ->whereIn('execution_status', ['applied_verified', 'applied_verified_simulated', 'submitted_awaiting_google_review'])
                ->orderByDesc('verified_at')
                ->limit(10)
                ->get();
    }

    public function monitoringScan(): ?ProfileGuardScan
    {
        return $this->location()->profileGuardScans()->latest('finished_at')->first();
    }

    public function customerInputActions(): Collection
    {
        return $this->actionsFor(['awaiting_customer', 'needs_confirmation']);
    }

    public function displayProposed(mixed $value): string
    {
        if (is_array($value)) {
            if (array_is_list($value)) {
                return collect($value)
                    ->map(fn (mixed $item): string => $this->displayProposed($item))
                    ->filter()
                    ->implode("\n");
            }

            $lines = [];

            foreach ($value as $key => $item) {
                if ($item === null || $item === '') {
                    continue;
                }

                $lines[] = ucfirst((string) str_replace(['_', '-'], ' ', (string) $key)).': '.$this->displayProposed($item);
            }

            return implode("\n", $lines);
        }

        return filled($value) ? trim((string) $value) : '';
    }

    public function executionLabel(?string $status): string
    {
        return match ($status) {
            'applied_verified' => __('Applied and verified on Google'),
            'submitted_awaiting_google_review' => __('Submitted and awaiting Google review'),
            'applied_verified_simulated' => __('Verified in a simulated run (not a live Google change)'),
            'failed' => __('Failed'),
            default => __('In progress'),
        };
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

    public function approvalUrl(BusinessAction $action): ?string
    {
        $request = $action->authorizationRequest;

        if ($request === null || ! $request->isPending()) {
            return null;
        }

        $recipient = $request->recipients()
            ->where('user_id', auth()->id())
            ->where('delivery_status', 'pending')
            ->first();

        return $recipient instanceof BusinessRequestRecipient
            ? app(BusinessRequestService::class)->secureUrl($recipient)
            : null;
    }

    private function location(): Location
    {
        $tenant = Filament::getTenant();
        abort_if($tenant === null, 404);
        $location = $tenant->locations()->findOrFail($this->locationId);
        abort_unless(app(LocationAccessService::class)->canAccess(auth()->user(), $location), 403);

        return $location;
    }

    /**
     * @param  array<int, string>  $statuses
     */
    private function actionsFor(array $statuses): Collection
    {
        $plan = $this->activePlan();

        return $plan === null
            ? collect()
            : $plan->actions()->whereIn('status', $statuses)->orderBy('priority')->get();
    }
}
