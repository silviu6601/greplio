<?php

namespace App\Filament\Dashboard\Resources\AlertNotificationPreferences\Pages;

use App\Filament\Dashboard\Resources\AlertNotificationPreferences\AlertNotificationPreferenceResource;
use App\Filament\Dashboard\Support\HasPageHelp;
use App\Filament\Dashboard\Widgets\MobileAppNotificationsGuide;
use App\Filament\Dashboard\Widgets\NotificationCenterGuide;
use Filament\Actions\CreateAction;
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
            CreateAction::make(),
        ];
    }

    /**
     * @return array<int, class-string<NotificationCenterGuide>>
     */
    public function getHeaderWidgets(): array
    {
        return [NotificationCenterGuide::class, MobileAppNotificationsGuide::class];
    }
}
