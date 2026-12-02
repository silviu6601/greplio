<?php

namespace App\Filament\Dashboard\Pages;

use App\Models\BusinessAction;
use App\Models\BusinessGrowthPlan;
use App\Models\BusinessRequestRecipient;
use App\Models\Location;
use App\Models\ProfileAudit;
use App\Services\BusinessManager\BusinessRequestService;
use App\Services\LocationAccessService;
use App\Services\ProfileOptimization\ProfileOptimizationService;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Pages\Page;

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
}
