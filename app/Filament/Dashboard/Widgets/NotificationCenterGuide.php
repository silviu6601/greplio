<?php

namespace App\Filament\Dashboard\Widgets;

use Filament\Facades\Filament;
use Filament\Widgets\Widget;

class NotificationCenterGuide extends Widget
{
    protected string $view = 'filament.dashboard.widgets.notification-center-guide';

    protected static ?int $sort = -2;

    protected int|string|array $columnSpan = 'full';

    /* The device state must resolve with the page, never through a lazy round trip. */
    protected static bool $isLazy = false;

    public static function canView(): bool
    {
        return Filament::getTenant() !== null;
    }
}
