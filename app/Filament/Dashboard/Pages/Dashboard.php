<?php

namespace App\Filament\Dashboard\Pages;

use App\Constants\LocationOnboardingStatus;
use App\Filament\Dashboard\Pages\Location\Overview;
use App\Filament\Dashboard\Pages\Onboarding\AddLocation;
use App\Filament\Dashboard\Pages\Onboarding\ConnectGoogleBusiness;
use App\Filament\Dashboard\Support\TableStandard;
use App\Models\BusinessAiState;
use App\Models\BusinessGrowthPlan;
use App\Models\BusinessRequest;
use App\Models\Location;
use App\Models\LocationOnboarding;
use App\Services\BusinessManager\BusinessAssessmentService;
use App\Services\BusinessManager\BusinessContextService;
use App\Services\BusinessTwin\BusinessRecommendations;
use App\Services\ContinuousIntelligence\ContinuousIntelligenceService;
use App\Services\GoogleBusiness\BundleSocialException;
use App\Services\GoogleBusiness\GoogleBusinessConnectionService;
use App\Services\LocationAccessService;
use App\Services\LocationManagementService;
use App\Services\LocationOnboardingService;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Collection;

class Dashboard extends Page implements HasTable
{
    use InteractsWithTable;

    protected string $view = 'filament.dashboard.pages.welcome';

    public ?string $connectionError = null;

    public function removeLocationAction(): Action
    {
        return Action::make('removeLocation')
            ->label(__('Remove location'))
            ->icon('heroicon-o-trash')
            ->color('danger')
            ->requiresConfirmation()
            ->modalHeading(__('Remove this location?'))
            ->modalDescription(__('Removing this location from Greplio does not delete its public Google Business Profile. It removes the Greplio connection, assigned access, and any scheduled posts managed through Greplio.'))
            ->modalIcon('heroicon-o-trash')
            ->modalIconColor('danger')
            ->modalSubmitActionLabel(__('Remove location'))
            ->action(function (array $arguments): void {
                $this->removeLocation((int) $arguments['locationId']);
            });
    }

    public function cancelOnboardingAction(): Action
    {
        return Action::make('cancelOnboarding')
            ->label(__('Cancel setup'))
            ->icon('heroicon-o-x-mark')
            ->color('danger')
            ->requiresConfirmation()
            ->modalHeading(__('Cancel this location setup?'))
            ->modalDescription(__('This keeps your Greplio workspace. It removes the unfinished Google setup and any isolated provider team created for it.'))
            ->modalIcon('heroicon-o-x-mark')
            ->modalIconColor('danger')
            ->modalSubmitActionLabel(__('Cancel setup'))
            ->action(function (array $arguments): void {
                $this->cancelOnboarding((int) $arguments['onboardingId']);
            });
    }

    public function disconnectGoogleAction(): Action
    {
        return Action::make('disconnectGoogle')
            ->label(__('Disconnect Google'))
            ->icon('heroicon-o-link-slash')
            ->color('danger')
            ->requiresConfirmation()
            ->modalHeading(__('Disconnect Google Business Profile?'))
            ->modalDescription(__('This does not delete the public Google Business Profile. It removes the Greplio connection and any scheduled posts for this account from bundle.social. You can reconnect later.'))
            ->modalIcon('heroicon-o-link-slash')
            ->modalIconColor('danger')
            ->modalSubmitActionLabel(__('Disconnect Google'))
            ->action(function (array $arguments): void {
                $this->disconnectGoogle((int) $arguments['locationId']);
            });
    }

    public function getTitle(): string
    {
        return __('Welcome to Greplio!');
    }

    /** Both screens bring their own heading. */
    public function getHeading(): ?string
    {
        return null;
    }

    /** No business yet, whether or not a setup was started earlier. */
    public function isFirstVisit(): bool
    {
        return $this->locations()->isEmpty();
    }

    public function table(Table $table): Table
    {
        $statuses = ['connected' => __('Connected'), 'connecting' => __('Setup in progress'), 'error' => __('Needs attention'), 'not_connected' => __('Not connected yet')];

        return TableStandard::apply($table)
            ->query(fn () => app(LocationAccessService::class)->visibleLocations(auth()->user(), Filament::getTenant())->reorder())
            ->defaultSort('name')
            ->columns([
                TextColumn::make('name')->label(__('Business'))->weight('semibold')->wrap()->searchable()->sortable()
                    ->description(fn (Location $record): ?string => $record->formattedGoogleAddress()),
                TextColumn::make('google_connection_status')->label(__('Google'))->badge()->sortable()
                    ->formatStateUsing(fn (Location $record): string => $statuses[$record->googleStatus()->value] ?? $statuses['not_connected'])
                    ->color(fn (Location $record): string => $record->isGoogleConnected() ? 'success' : ($record->googleStatus()->value === 'error' ? 'danger' : 'gray')),
                TextColumn::make('found')->label(__('What I found'))->wrap()->placeholder('—')->getStateUsing(fn (Location $record): ?string => $this->finding($record)),
            ])
            ->filters([
                SelectFilter::make('google_connection_status')->label(__('Google'))->options($statuses),
            ])
            ->recordActions([
                Action::make('openBusiness')->label(__('Open'))->icon('heroicon-o-arrow-right')->link()
                    ->url(fn (Location $record): string => Overview::getUrl(['location' => $record->getKey()], true, 'dashboard', Filament::getTenant())),
                Action::make('connect')->label(fn (Location $record): string => $record->bundle_team_id ? __('Reconnect Google') : __('Connect Google'))
                    ->icon(fn (Location $record): string => $record->bundle_team_id ? 'heroicon-o-arrow-path' : 'heroicon-o-link')
                    ->visible(fn (Location $record): bool => $this->canManageLocation($record) && ! $record->isGoogleConnected())
                    ->link()
                    ->url(fn (Location $record): string => ConnectGoogleBusiness::getUrl(['location' => $record->getKey()], true, 'dashboard', Filament::getTenant())),
                ActionGroup::make([
                    Action::make('seeReview')->label(__('See my review'))->icon('heroicon-o-sparkles')
                        ->visible(fn (Location $record): bool => $this->hasCompletedProfileAudit($record))
                        ->url(fn (Location $record): string => ProfileOptimization::getUrl(['location' => $record->getKey()], true, 'dashboard', Filament::getTenant())),
                    Action::make('retryReview')->label(__('Try my review again'))->icon('heroicon-o-arrow-path')
                        ->visible(fn (Location $record): bool => $this->canManageLocation($record)
                            && $this->businessManagerSnapshot($record)['state']?->assessment_status === 'failed' && ! $this->hasCompletedProfileAudit($record))
                        ->action(fn (Location $record) => $this->retryBusinessAssessment($record->getKey())),
                    Action::make('access')->label(__('Manage access'))->icon('heroicon-o-user-group')
                        ->visible(fn (): bool => $this->canManageAssignments())
                        ->url(fn (Location $record): string => ManageLocationAccess::getUrl(['location' => $record->getKey()], true, 'dashboard', Filament::getTenant())),
                    Action::make('disconnect')->label(__('Disconnect Google'))->icon('heroicon-o-link-slash')->color('danger')
                        ->visible(fn (Location $record): bool => $this->canManageLocation($record) && $record->isGoogleConnected())
                        ->action(fn (Location $record) => $this->replaceMountedAction('disconnectGoogle', ['locationId' => $record->getKey()])),
                    Action::make('remove')->label(__('Remove location'))->icon('heroicon-o-trash')->color('danger')
                        ->visible(fn (Location $record): bool => $this->canRemoveLocation($record))
                        ->action(fn (Location $record) => $this->replaceMountedAction('removeLocation', ['locationId' => $record->getKey()])),
                ])->icon('heroicon-o-ellipsis-horizontal')->label(fn (Location $record): string => __('Manage location :location', ['location' => $record->name])),
            ])
            ->emptyStateHeading(TableStandard::emptyHeading($table, __('No businesses yet')))
            ->emptyStateDescription(TableStandard::emptyDescription($table, __('Add your first business to get started.')));
    }

    /** What the newest assessment of this business says, or null when there is nothing to say. */
    private function finding(Location $location): ?string
    {
        ['state' => $state, 'plan' => $plan] = $this->businessManagerSnapshot($location);

        return match (true) {
            in_array($state?->assessment_status, ['queued', 'running'], true) => __("I'm getting to know your business and reviewing your Google Business Profile."),
            $state?->assessment_status === 'completed' && $plan !== null => $this->openOpportunityMessage($location, $plan) ?? $this->customerManagerMessage($plan),
            $state?->assessment_status === 'failed' => $this->hasCompletedProfileAudit($location)
                ? __('Your latest review is ready. Open your profile growth plan to see what I found.')
                : __("I couldn't finish my review yet."),
            default => null,
        };
    }

    /** The same open items Home and Growth Opportunities show, so this list never says there is nothing. */
    private function openOpportunityMessage(Location $location, BusinessGrowthPlan $plan): ?string
    {
        // A specific question the plan is waiting on stays the message.
        if (in_array(data_get($plan->next_action, 'action_key'), ['confirm_primary_category', 'confirm_services', 'confirm_opening_hours', 'confirm_business_description', 'upload_business_photo'], true)) {
            return null;
        }

        $count = app(BusinessRecommendations::class)->open($location)->count()
            ?: app(ContinuousIntelligenceService::class)->open($location)->count();

        return $count === 0 ? null : trans_choice("I've reviewed your Google Business Profile and found :count way to attract more customers.|I've reviewed your Google Business Profile and found :count ways to attract more customers.", $count);
    }

    public function connectGoogleBusiness(): void
    {
        $tenant = Filament::getTenant();
        abort_if($tenant === null, 404);
        abort_unless(app(LocationAccessService::class)->canCreate(auth()->user(), $tenant), 403);

        $connectionService = app(GoogleBusinessConnectionService::class);
        $this->connectionError = null;

        if (! $connectionService->isConfigured()) {
            $this->connectionError = __('I can\'t connect to Google yet. Please ask your Greplio administrator to finish the setup.');

            return;
        }

        $onboardingService = app(LocationOnboardingService::class);
        $onboarding = $onboardingService->start(auth()->user(), $tenant);

        // Google already said yes: only the choice of business is left.
        if ($onboarding->statusEnum() === LocationOnboardingStatus::READY) {
            $this->redirect(AddLocation::getUrl([], true, 'dashboard', $tenant));

            return;
        }

        try {
            $url = $onboardingService->connectUrl(
                $onboarding,
                auth()->user(),
                $connectionService->callbackUrl($onboarding, $tenant),
            );
        } catch (BundleSocialException) {
            $connectionService->markOnboardingError($onboarding);
            $this->connectionError = __("I couldn't start the Google connection. Please try again in a moment.");

            return;
        }

        $this->redirect($url);
    }

    /**
     * @return Collection<int, Location>
     */
    public function locations(): Collection
    {
        $tenant = Filament::getTenant();

        if ($tenant === null) {
            return collect();
        }

        return app(LocationAccessService::class)
            ->visibleLocations(auth()->user(), $tenant)
            ->orderBy('name')
            ->get();
    }

    /**
     * @return Collection<int, LocationOnboarding>
     */
    public function pendingOnboardings(): Collection
    {
        $tenant = Filament::getTenant();

        if ($tenant === null) {
            return collect();
        }

        return app(LocationOnboardingService::class)->pendingFor(auth()->user(), $tenant);
    }

    public function resumeOnboarding(): void
    {
        $tenant = Filament::getTenant();
        abort_if($tenant === null, 404);
        abort_unless(app(LocationAccessService::class)->canCreate(auth()->user(), $tenant), 403);

        $this->redirect(AddLocation::getUrl([], true, 'dashboard', $tenant));
    }

    public function cancelOnboarding(int $id): void
    {
        $tenant = Filament::getTenant();
        abort_if($tenant === null, 404);
        $service = app(LocationOnboardingService::class);

        try {
            $service->cancel($service->findForUser($id, auth()->user(), $tenant), auth()->user());
        } catch (BundleSocialException) {
            Notification::make()
                ->title(__("I couldn't cancel that location setup yet."))
                ->body(__('Please try again in a moment, or continue the setup.'))
                ->danger()
                ->send();

            return;
        }

        Notification::make()
            ->title(__('Location setup cancelled'))
            ->success()
            ->send();
    }

    public function disconnectGoogle(int $id): void
    {
        $location = $this->manageableLocation($id);

        try {
            app(GoogleBusinessConnectionService::class)->disconnect($location);
        } catch (BundleSocialException) {
            Notification::make()
                ->title(__("I couldn't disconnect Google yet."))
                ->body(__('Please try again in a moment. The location has not been changed.'))
                ->danger()
                ->send();

            return;
        }

        Notification::make()
            ->title(__('Google disconnected'))
            ->body(__('The location is still in Greplio. You can reconnect it whenever you are ready.'))
            ->success()
            ->send();
    }

    public function removeLocation(int $id): void
    {
        $location = $this->removableLocation($id);

        if ($location === null) {
            Notification::make()
                ->title(__('This location has already been removed.'))
                ->success()
                ->send();

            return;
        }

        try {
            app(LocationManagementService::class)->remove($location);
        } catch (BundleSocialException) {
            Notification::make()
                ->title(__("I couldn't remove that location yet."))
                ->body(__('Please try again in a moment. The location has not been changed.'))
                ->danger()
                ->send();

            return;
        }

        Notification::make()
            ->title(__('Location removed'))
            ->success()
            ->send();

        // The header and Home link may still point at the removed business.
        $this->redirect(static::getUrl());
    }

    public function canCreateLocation(): bool
    {
        $tenant = Filament::getTenant();

        return $tenant !== null
            && app(LocationAccessService::class)->canCreate(auth()->user(), $tenant);
    }

    public function canManageAssignments(): bool
    {
        $tenant = Filament::getTenant();

        return $tenant !== null
            && app(LocationAccessService::class)->canManageAssignments(auth()->user(), $tenant);
    }

    public function canManageLocation(Location $location): bool
    {
        return app(LocationAccessService::class)->canManage(auth()->user(), $location);
    }

    /**
     * @return array{state: ?BusinessAiState, plan: ?BusinessGrowthPlan, request: ?BusinessRequest}
     */
    public function businessManagerSnapshot(Location $location): array
    {
        $state = app(BusinessContextService::class)->state($location);
        $plan = $location->businessGrowthPlans()->where('status', 'active')->latest('version')->first();
        $request = $location->businessRequests()->where('status', 'pending')->latest()->first();

        return ['state' => $state, 'plan' => $plan, 'request' => $request];
    }

    /**
     * The dashboard card reads the Business AI assessment, while the profile page
     * reads ProfileAudit. Reconcile the two signals so a failed assessment does
     * not hide an already-completed profile review.
     */
    public function hasCompletedProfileAudit(Location $location): bool
    {
        return $location->profileAudits()
            ->whereIn('status', ['completed', 'completed_partial'])
            ->exists();
    }

    public function customerManagerMessage(?BusinessGrowthPlan $plan): string
    {
        if (! $plan instanceof BusinessGrowthPlan) {
            return __("I've reviewed your Google Business Profile. I don't have a new finding to share yet.");
        }

        $actionKey = (string) data_get($plan->next_action, 'action_key', '');

        return match ($actionKey) {
            'confirm_primary_category' => __("I've reviewed your Google Business Profile. Could you confirm the main category for your business?"),
            'confirm_services' => __("I've reviewed your Google Business Profile. Could you confirm the main services customers should see?"),
            'confirm_opening_hours' => __("I've reviewed your Google Business Profile. Could you confirm your regular and holiday opening hours?"),
            'confirm_business_description' => __("I've reviewed your Google Business Profile. Could you confirm what your business does and who it helps?"),
            'upload_business_photo' => __("I've reviewed your Google Business Profile. Could you send me a real photo of your business that you're authorized to use?"),
            default => __("I've reviewed your Google Business Profile. I haven't found a priority change that is worth asking you to make right now."),
        };
    }

    public function retryBusinessAssessment(int $locationId): void
    {
        $location = $this->manageableLocation($locationId);

        try {
            app(BusinessAssessmentService::class)->request($location, 'manual');
        } catch (\Throwable) {
            Notification::make()
                ->title(__("I couldn't start that review right now."))
                ->body(__('Please try again in a moment.'))
                ->danger()
                ->send();

            return;
        }

        Notification::make()
            ->title(__("I'm reviewing this business again."))
            ->success()
            ->send();
    }

    public function canRemoveLocation(Location $location): bool
    {
        return app(LocationAccessService::class)->canRemove(auth()->user(), $location);
    }

    private function manageableLocation(int $id): Location
    {
        $tenant = Filament::getTenant();
        abort_if($tenant === null, 404);

        $location = $tenant->locations()->findOrFail($id);
        abort_unless(app(LocationAccessService::class)->canManage(auth()->user(), $location), 403);

        return $location;
    }

    private function removableLocation(int $id): ?Location
    {
        $tenant = Filament::getTenant();
        abort_if($tenant === null, 404);

        $location = $tenant->locations()->find($id);

        if ($location === null) {
            return null;
        }

        abort_unless(app(LocationAccessService::class)->canRemove(auth()->user(), $location), 403);

        return $location;
    }
}
