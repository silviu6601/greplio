<?php

namespace App\Filament\Dashboard\Widgets;

use App\Filament\Dashboard\Pages\GreplioDocumentation;
use App\Filament\Dashboard\Pages\SetupGreplio;
use App\Services\Greplio\Onboarding\GreplioOnboardingChecklistService;
use Filament\Facades\Filament;
use Filament\Widgets\Widget;

class GreplioGettingStartedWidget extends Widget
{
    protected string $view = 'filament.dashboard.widgets.greplio-getting-started-widget';

    protected int|string|array $columnSpan = 1;

    protected ?string $pollingInterval = null;

    /**
     * @return array{completed: int, total: int, percent: int, next: ?array<string, mixed>}|null
     */
    public function setupSummary(): ?array
    {
        $tenant = Filament::getTenant();
        $user = auth()->user();

        if ($tenant === null || $user === null) {
            return null;
        }

        $service = app(GreplioOnboardingChecklistService::class);

        if (! $service->canViewChecklist($tenant, $user)) {
            return null;
        }

        $items = $service->checklistForTenant($tenant, $user);
        $total = count($items);
        $completed = collect($items)->where('completed', true)->count();

        return [
            'completed' => $completed,
            'total' => $total,
            'percent' => $total === 0 ? 0 : (int) round(($completed / $total) * 100),
            'next' => collect($items)->firstWhere('completed', false),
        ];
    }

    public function setupUrl(): string
    {
        return SetupGreplio::getUrl();
    }

    public function documentationUrl(): string
    {
        return GreplioDocumentation::getUrl();
    }

    public static function canView(): bool
    {
        return Filament::getTenant() !== null
            && auth()->user()?->canAccessTenant(Filament::getTenant()) === true;
    }
}
