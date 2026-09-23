<?php

namespace App\Filament\Dashboard\Resources\AlertNotificationPreferences\Pages;

use App\Filament\Dashboard\Resources\AlertNotificationPreferences\AlertNotificationPreferenceResource;
use App\Filament\Dashboard\Support\HasPageHelp;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Contracts\Support\Htmlable;

/**
 * Step 37C — the granular event rules still exist and stay editable, but they
 * live behind "Advanced notification rules" instead of under the customer
 * category screen.
 */
class AdvancedNotificationRules extends ListRecords
{
    use HasPageHelp;

    protected string $pageHelpKey = 'notification_preferences';

    protected static string $resource = AlertNotificationPreferenceResource::class;

    protected static ?string $slug = 'advanced-rules';

    protected static bool $shouldRegisterNavigation = false;

    public function getTitle(): string|Htmlable
    {
        return __('Advanced notification rules');
    }

    public function getSubheading(): string|Htmlable|null
    {
        return __('One row per notification the engine can send. Most workspaces never need this screen — the categories above cover normal use.');
    }

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->label(__('Add custom rule'))
                ->color('gray'),
        ];
    }
}
