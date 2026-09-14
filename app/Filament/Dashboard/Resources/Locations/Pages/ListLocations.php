<?php

namespace App\Filament\Dashboard\Resources\Locations\Pages;

use App\Constants\GreplioGoLiveState;
use App\Constants\GreplioSetupProfile;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\LocationGroups;
use App\Filament\Dashboard\Resources\Locations\LocationResource;
use App\Filament\Dashboard\Support\GreplioActionStyle;
use App\Filament\Dashboard\Support\HasPageHelp;
use App\Models\User;
use App\Services\Greplio\Access\LocationAccessService;
use App\Services\Greplio\DataForSeoConnectionCheckService;
use App\Services\Greplio\GoLive\GreplioActivationService;
use App\Services\Greplio\GoLive\GreplioGoLiveReadinessService;
use App\Services\Greplio\GoLive\GreplioSetupProfileService;
use App\Services\TenantPermissionService;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\CreateAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Contracts\Support\Htmlable;

class ListLocations extends ListRecords
{
    use HasPageHelp;

    protected string $pageHelpKey = 'locations';

    protected static string $resource = LocationResource::class;

    public function getSubheading(): string|Htmlable|null
    {
        return $this->subheadingWithHelp(__('Manage the places Greplio monitors and their Google review links.'));
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('goLive')
                ->label(__('Go live'))
                ->icon('heroicon-o-rocket-launch')
                ->color('success')
                ->tooltip(__('Turn on Greplio monitoring and preparation for your locations.'))
                ->requiresConfirmation()
                ->modalHeading(__('Go live with Greplio?'))
                ->modalDescription(__('Greplio will start monitoring and preparing work for your locations. Nothing is published or sent without your approval.'))
                ->modalSubmitActionLabel(__('Go live'))
                ->visible(fn (): bool => self::canManagePortfolio() && self::tenantIsNotLive() && self::hasNoBlockedLocations())
                ->action(function (): void {
                    $tenant = Filament::getTenant();
                    $user = auth()->user();

                    if ($tenant === null || $user === null) {
                        return;
                    }

                    $result = app(GreplioActivationService::class)->activate($tenant, $user);

                    Notification::make()
                        ->title($result['message'])
                        ->{$result['queued'] ? 'success' : 'info'}()
                        ->send();
                }),
            GreplioActionStyle::primary(
                Action::make('addLocationFromGoogle')
                    ->label(__('Add Location'))
                    ->icon('heroicon-o-map-pin')
                    ->tooltip(__('Search Google, confirm the details, and save the location Greplio should monitor.'))
                    ->url(LocationResource::getUrl('add-from-google'))
                    ->visible(fn (): bool => LocationResource::canCreate())
            ),
            GreplioActionStyle::secondary(
                Action::make('importLocations')
                    ->label(__('Import locations'))
                    ->icon('heroicon-o-arrow-up-tray')
                    ->tooltip(__('Add several locations at once from a CSV file.'))
                    ->url(fn (): string => ImportLocations::getUrl())
                    ->visible(fn (): bool => LocationResource::canCreate())
            ),
            ActionGroup::make([
                GreplioActionStyle::secondary(
                    Action::make('locationGroups')
                        ->label(__('Location groups'))
                        ->icon('heroicon-o-map')
                        ->tooltip(__('Group locations and give regional managers access to only their locations.'))
                        ->url(fn (): string => LocationGroups::getUrl([], true, 'dashboard', tenant: Filament::getTenant()))
                        ->visible(fn (): bool => self::canManagePortfolio())
                ),
                GreplioActionStyle::secondary(
                    Action::make('businessSettings')
                        ->label(__('Business settings'))
                        ->icon('heroicon-o-building-office-2')
                        ->tooltip(__('Apply workspace defaults for autonomy, owner and review growth.'))
                        ->visible(fn (): bool => self::canManagePortfolio())
                        ->fillForm(fn (): array => [
                            'profile' => GreplioSetupProfile::MANAGED,
                            'default_operations_owner_user_id' => null,
                            'confirmed_external_autonomy' => false,
                        ])
                        ->schema([
                            Select::make('profile')
                                ->label(__('How should Greplio run?'))
                                ->helperText(__('Managed keeps external actions on approval. Autopilot prepares and runs more automatically within your limits.'))
                                ->options([
                                    GreplioSetupProfile::MANAGED => __('Managed (approval required)'),
                                    GreplioSetupProfile::AUTOPILOT => __('Autopilot (within limits)'),
                                ])
                                ->default(GreplioSetupProfile::MANAGED)
                                ->required(),
                            Select::make('default_operations_owner_user_id')
                                ->label(__('Default operations owner'))
                                ->helperText(__('Used when a location has no responsible person yet.'))
                                ->options(fn (): array => Filament::getTenant() === null
                                    ? []
                                    : User::query()
                                        ->whereHas('tenants', fn ($query) => $query->where('tenant_id', Filament::getTenant()->getKey()))
                                        ->orderBy('name')
                                        ->pluck('name', 'id')
                                        ->toArray())
                                ->searchable()
                                ->nullable(),
                            Checkbox::make('confirmed_external_autonomy')
                                ->label(__('I understand that Autopilot may run some external actions automatically within my limits.'))
                                ->visible(fn (Get $get): bool => $get('profile') === GreplioSetupProfile::AUTOPILOT),
                        ])
                        ->modalHeading(__('Business settings'))
                        ->modalDescription(__('Apply workspace defaults. Existing autonomy limits and feature gates stay authoritative.'))
                        ->modalSubmitActionLabel(__('Apply settings'))
                        ->action(function (array $data): void {
                            $tenant = Filament::getTenant();
                            $user = auth()->user();

                            if ($tenant === null || $user === null) {
                                return;
                            }

                            $result = app(GreplioSetupProfileService::class)->apply(
                                $tenant,
                                $user,
                                (string) $data['profile'],
                                (bool) ($data['confirmed_external_autonomy'] ?? false),
                                $data['default_operations_owner_user_id'] !== null
                                    ? (int) $data['default_operations_owner_user_id']
                                    : null,
                            );

                            Notification::make()
                                ->title($result['applied'] ? __('Business settings applied') : __('Confirmation required'))
                                ->body($result['reason'] ?? null)
                                ->{$result['applied'] ? 'success' : 'warning'}()
                                ->send();
                        })
                ),
                GreplioActionStyle::secondary(
                    CreateAction::make()
                        ->label(__('Add manually'))
                        ->tooltip(__('Use manual setup only when Google data is not available yet.'))
                ),
                GreplioActionStyle::secondary(
                    Action::make('checkDataForSeoConnection')
                        ->label(__('Check DataForSEO connection'))
                        ->icon('heroicon-o-signal')
                        ->tooltip(__('Admin/debug check for provider readiness. Normal setup starts with Google profile search.'))
                        ->visible(fn (): bool => self::canManageReviewSyncs() && self::canUseDebugActions())
                        ->action(function (DataForSeoConnectionCheckService $connectionCheckService): void {
                            $result = $connectionCheckService->check();
                            $notification = Notification::make();

                            ($result['ok'] ? $notification->success() : $notification->warning())
                                ->title($result['title'])
                                ->body($result['message'])
                                ->send();
                        })
                ),
            ])
                ->label(__('More actions'))
                ->icon('heroicon-o-ellipsis-vertical')
                ->iconButton()
                ->visible(fn (): bool => LocationResource::canCreate() || (self::canManageReviewSyncs() && self::canUseDebugActions())),
        ];
    }

    private static function canManagePortfolio(): bool
    {
        $tenant = Filament::getTenant();
        $user = auth()->user();

        if ($tenant === null || $user === null || ! $user->canAccessTenant($tenant)) {
            return false;
        }

        return app(TenantPermissionService::class)->tenantUserHasPermissionTo(
            $tenant,
            $user,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
        );
    }

    private static function tenantIsNotLive(): bool
    {
        $state = Filament::getTenant()?->getAttribute('go_live_state');

        return ! in_array($state, [
            GreplioGoLiveState::ACTIVATION_QUEUED,
            GreplioGoLiveState::ACTIVATING,
            GreplioGoLiveState::LIVE,
            GreplioGoLiveState::LIVE_WITH_EXCEPTIONS,
        ], true);
    }

    /**
     * Activation stays available with "action required" locations (the
     * canonical service supports live-with-exceptions), but not while any
     * location is hard-blocked. Readiness semantics are unchanged.
     */
    private static function hasNoBlockedLocations(): bool
    {
        $tenant = Filament::getTenant();
        $user = auth()->user();

        if ($tenant === null || $user === null) {
            return false;
        }

        $locationIds = app(LocationAccessService::class)
            ->accessibleLocationIds($user, $tenant)
            ->map(fn ($id): int => (int) $id)
            ->values()
            ->all();

        if ($locationIds === []) {
            return false;
        }

        $readiness = app(GreplioGoLiveReadinessService::class)
            ->tenantReadiness($tenant, $locationIds);

        return (int) ($readiness['blocked_locations'] ?? 0) === 0;
    }

    private static function canManageReviewSyncs(): bool
    {
        if (Filament::getTenant() === null || auth()->user() === null) {
            return false;
        }

        return app(TenantPermissionService::class)->tenantUserHasPermissionTo(
            Filament::getTenant(),
            auth()->user(),
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_SYNCS,
        );
    }

    private static function canUseDebugActions(): bool
    {
        return (auth()->user()?->isAdmin() ?? false)
            || filter_var(config('services.dataforseo.debug', false), FILTER_VALIDATE_BOOL);
    }
}
