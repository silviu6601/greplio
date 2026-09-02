<?php

namespace App\Filament\Dashboard\Widgets;

use Filament\Facades\Filament;
use Filament\Widgets\Widget;

class MobileAppNotificationsGuide extends Widget
{
    protected string $view = 'filament.dashboard.widgets.mobile-app-notifications-guide';

    protected int|string|array $columnSpan = 'full';

    protected static ?int $sort = -1;

    protected static bool $isLazy = false;

    public static function canView(): bool
    {
        return Filament::getTenant() !== null
            && auth()->user()?->canAccessTenant(Filament::getTenant()) === true;
    }
}
