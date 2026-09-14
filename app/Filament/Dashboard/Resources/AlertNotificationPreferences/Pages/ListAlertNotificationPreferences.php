<?php

namespace App\Filament\Dashboard\Resources\AlertNotificationPreferences\Pages;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\AlertNotificationPreferences\AlertNotificationPreferenceResource;
use App\Filament\Dashboard\Resources\StaffWorkingSchedules\StaffWorkingScheduleResource;
use App\Filament\Dashboard\Support\HasPageHelp;
use App\Filament\Dashboard\Widgets\MobileAppNotificationsGuide;
use App\Filament\Dashboard\Widgets\NotificationCenterGuide;
use App\Services\Greplio\AlertNotificationPreferenceService;
use App\Services\TenantPermissionService;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Contracts\Support\Htmlable;

class ListAlertNotificationPreferences extends ListRecords
{
    use HasPageHelp;

    protected string $pageHelpKey = 'notification_preferences';

    protected static string $resource = AlertNotificationPreferenceResource::class;

    public function getSubheading(): string|Htmlable|null
    {
        return $this->subheadingWithHelp(__('Choose where Greplio sends alerts, reminders, and reports.'));
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('createDefaults')
                ->label(__('Use recommended defaults'))
                ->icon('heroicon-o-sparkles')
                ->color('gray')
                ->tooltip(__('Create sensible in-app notification preferences for this workspace.'))
                ->visible(fn (): bool => self::canManagePreferences())
                ->requiresConfirmation()
                ->modalHeading(__('Use recommended notification defaults?'))
                ->modalDescription(__('Greplio will create in-app notification preferences for this workspace. You can change them at any time.'))
                ->modalSubmitActionLabel(__('Create defaults'))
                ->action(function (): void {
                    $tenant = Filament::getTenant();

                    if ($tenant === null) {
                        return;
                    }

                    app(AlertNotificationPreferenceService::class)->createDefaultInAppPreferences($tenant);

                    Notification::make()
                        ->title(__('Notification preferences configured'))
                        ->success()
                        ->send();
                }),
            Action::make('workingHours')
                ->label(__('Working hours'))
                ->icon('heroicon-o-clock')
                ->color('gray')
                ->tooltip(__('Set the hours Greplio uses to time notifications for each person.'))
                ->url(fn (): string => StaffWorkingScheduleResource::getUrl('index', [], true, 'dashboard', tenant: Filament::getTenant()))
                ->visible(fn (): bool => self::canManagePreferences()),
            CreateAction::make(),
        ];
    }

    private static function canManagePreferences(): bool
    {
        $tenant = Filament::getTenant();
        $user = auth()->user();

        if ($tenant === null || $user === null || ! $user->canAccessTenant($tenant)) {
            return false;
        }

        return app(TenantPermissionService::class)->tenantUserHasPermissionTo(
            $tenant,
            $user,
            TenancyPermissionConstants::PERMISSION_UPDATE_TENANT_SETTINGS,
        );
    }

    /**
     * @return array<int, class-string<NotificationCenterGuide>>
     */
    public function getHeaderWidgets(): array
    {
        return [NotificationCenterGuide::class, MobileAppNotificationsGuide::class];
    }
}
