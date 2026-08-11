<?php

namespace App\Filament\Dashboard\Resources\Locations\Pages;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\Locations\LocationResource;
use App\Filament\Dashboard\Support\GreplioActionStyle;
use App\Filament\Dashboard\Support\HasPageHelp;
use App\Services\Greplio\DataForSeoConnectionCheckService;
use App\Services\TenantPermissionService;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\CreateAction;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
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
            $this->getHowItWorksHiddenAction(),
            GreplioActionStyle::primary(
                Action::make('addLocationFromGoogle')
                    ->label(__('Add Location'))
                    ->icon('heroicon-o-map-pin')
                    ->tooltip(__('Search Google, confirm the details, and save the location Greplio should monitor.'))
                    ->url(LocationResource::getUrl('add-from-google'))
                    ->visible(fn (): bool => LocationResource::canCreate())
            ),
            ActionGroup::make([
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
