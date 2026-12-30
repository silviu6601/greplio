<?php

namespace App\Filament\Admin\Pages;

use App\Models\BusinessAction;
use App\Models\Location;
use App\Services\BusinessManager\BusinessAssessmentService;
use App\Services\BusinessManager\BusinessContextService;
use App\Services\BusinessTwin\BusinessTwinService;
use App\Services\ProfileOptimization\ProfileChangeExecutionService;
use App\Services\ProfileOptimization\ProfileOptimizationService;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Collection;
use Symfony\Component\HttpFoundation\StreamedResponse;

class BusinessManagers extends Page
{
    protected string $view = 'filament.admin.pages.business-managers';

    protected static ?string $navigationLabel = 'Business AI Managers';

    protected static ?int $navigationSort = 2;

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
        return __('Per-location assessment, growth planning, customer requests, costs and operational state.');
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    public function managerRows(): Collection
    {
        return Location::query()
            ->with(['tenant', 'businessAiState'])
            ->whereNotNull('google_location_id')
            ->orderBy('name')
            ->get()
            ->map(function (Location $location): array {
                $state = $location->businessAiState ?? app(BusinessContextService::class)->state($location);
                $plan = $location->businessGrowthPlans()->where('status', 'active')->latest('version')->first();
                $request = $location->businessRequests()->where('status', 'pending')->latest()->first();
                $assessment = $location->businessAssessments()->latest()->first();
                $facts = $location->businessFacts()->current()->get();
                $profileAudit = $location->profileAudits()->latest()->first();

                return [
                    'location' => $location,
                    'state' => $state,
                    'plan' => $plan,
                    'request' => $request,
                    'assessment' => $assessment,
                    'actions' => $plan?->actions()->orderBy('priority')->get() ?? collect(),
                    'fact_count' => $facts->count(),
                    'provenance' => $facts->countBy('source_type')->all(),
                    'cost' => (float) $location->businessAssessments()->sum('estimated_cost_usd'),
                    'profile_cost' => (float) $location->profileAudits()->sum('estimated_cost_usd')
                        + (float) $location->providerCostEvents()->sum('amount_usd'),
                    'input_tokens' => (int) $location->businessAssessments()->sum('input_tokens'),
                    'output_tokens' => (int) $location->businessAssessments()->sum('output_tokens'),
                    'profile_audit' => $profileAudit,
                    'profile_actions' => $plan?->actions()
                        ->where('allowed_operation', 'profile_update')
                        ->orderBy('priority')
                        ->get() ?? collect(),
                ];
            });
    }

    /** The supplier answers as received, for internal diagnosis. */
    public function downloadOriginals(int $locationId): StreamedResponse
    {
        $this->authorizeAdmin();
        $location = Location::query()->findOrFail($locationId);
        $originals = app(BusinessTwinService::class)->originals($location);

        return response()->streamDownload(
            fn () => print (json_encode($originals, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)),
            "business-twin-originals-{$location->getKey()}.json",
            ['Content-Type' => 'application/json'],
        );
    }

    public function retryAssessment(int $locationId): void
    {
        $this->authorizeAdmin();
        $location = Location::query()->findOrFail($locationId);

        try {
            app(BusinessAssessmentService::class)->request($location, 'manual');
        } catch (\Throwable $exception) {
            Notification::make()->title(__('Assessment could not start'))->body($exception->getMessage())->danger()->send();

            return;
        }

        Notification::make()->title(__('Assessment queued'))->success()->send();
    }

    public function togglePause(int $locationId): void
    {
        $this->authorizeAdmin();
        $location = Location::query()->findOrFail($locationId);
        $state = app(BusinessContextService::class)->state($location);

        if ($state->status === 'active') {
            app(BusinessContextService::class)->pause($location);
            $message = __('Business manager paused');
        } else {
            $state->forceFill([
                'status' => $location->isGoogleConnected() ? 'active' : 'disconnected',
                'next_assessment_at' => $location->isGoogleConnected() ? now() : null,
            ])->save();
            $message = __('Business manager resumed');
        }

        Notification::make()->title($message)->success()->send();
    }

    public function requestProfileAudit(int $locationId): void
    {
        $this->authorizeAdmin();
        $location = Location::query()->findOrFail($locationId);

        try {
            app(ProfileOptimizationService::class)->requestAudit($location, 'manual');
        } catch (\Throwable $exception) {
            Notification::make()->title(__('Profile review could not start'))->body($exception->getMessage())->danger()->send();

            return;
        }

        Notification::make()->title(__('Profile review queued'))->success()->send();
    }

    public function executeProfileAction(int $actionId): void
    {
        $this->authorizeAdmin();
        $action = BusinessAction::query()->findOrFail($actionId);

        try {
            app(ProfileChangeExecutionService::class)->execute($action);
        } catch (\Throwable $exception) {
            Notification::make()->title(__('Profile change could not run'))->body($exception->getMessage())->danger()->send();

            return;
        }

        Notification::make()
            ->title($action->refresh()->status === 'applied_verified' ? __('Profile change verified') : __('Profile change submitted'))
            ->success()
            ->send();
    }

    private function authorizeAdmin(): void
    {
        abort_unless(auth()->user()?->isAdmin(), 403);
    }
}
