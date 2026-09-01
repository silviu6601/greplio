<?php

namespace App\Filament\Agency\Pages;

use App\Jobs\Greplio\AggregateAgencyClientsJob;
use App\Models\Tenant;
use App\Services\Greplio\Agency\AgencyAccessService;
use App\Services\Greplio\Agency\GreplioAgencyCommandCenterService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Queue;
use UnitEnum;

/**
 * Step 16A — cross-client command center (persisted read model).
 *
 * Zero provider calls, zero AI calls, zero writes on render. Priority
 * classes are deterministic; no opaque client score.
 */
class AgencyCommandCenter extends Page implements HasActions
{
    use InteractsWithActions;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCommandLine;

    protected static string|UnitEnum|null $navigationGroup = 'Command Center';

    protected static ?int $navigationSort = 1;

    protected string $view = 'filament.agency.pages.agency-command-center';

    public static function getNavigationLabel(): string
    {
        return __('Command Center');
    }

    public function getTitle(): string
    {
        return __('Agency Command Center');
    }

    public function getSubheading(): string|Htmlable|null
    {
        return __('Which clients need attention, what Greplio has done, and where to go next — across every managed client, without opening each tenant.');
    }

    public static function canAccess(): bool
    {
        $user = auth()->user();

        return $user !== null && app(AgencyAccessService::class)->agencyForUser($user) !== null;
    }

    /**
     * @return array<string, mixed>
     */
    public function portfolio(): array
    {
        $user = auth()->user();
        $agency = $user !== null ? app(AgencyAccessService::class)->agencyForUser($user) : null;
        if ($user === null || $agency === null) {
            return ['clients' => [], 'priority_clients' => [], 'proof' => [], 'no_opaque_score' => true];
        }

        return app(GreplioAgencyCommandCenterService::class)->portfolio($agency, $user);
    }

    public function refreshCommandCenterAction(): Action
    {
        return Action::make('refreshCommandCenter')
            ->label(__('Refresh client summaries'))
            ->icon('heroicon-o-arrow-path')
            ->action(function (): void {
                $user = auth()->user();
                $agency = $user !== null ? app(AgencyAccessService::class)->agencyForUser($user) : null;
                if ($user === null || $agency === null) {
                    return;
                }

                Queue::push(new AggregateAgencyClientsJob((int) $agency->id));
                Notification::make()
                    ->title(__('Client summary refresh queued.'))
                    ->body(__('The command center updates in the background; no provider calls are made.'))
                    ->success()
                    ->send();
            });
    }

    public function clientDeepLink(int $tenantId, string $page): string
    {
        $user = auth()->user();
        $agency = $user !== null ? app(AgencyAccessService::class)->agencyForUser($user) : null;
        $tenant = $agency !== null && $user !== null
            ? Tenant::query()
                ->whereIn('id', app(AgencyAccessService::class)->authorizedTenantIds($user, $agency))
                ->whereKey($tenantId)
                ->first()
            : null;
        if ($tenant === null) {
            return '';
        }

        $route = match ($page) {
            'reviews' => 'filament.dashboard.resources.reviews.index',
            'posts' => 'filament.dashboard.resources.google-posts.index',
            'growth' => 'filament.dashboard.pages.growth-and-issues',
            'visibility' => 'filament.dashboard.pages.local-visibility',
            'hq' => 'filament.dashboard.pages.hq-intelligence',
            'setup' => 'filament.dashboard.pages.setup-go-live',
            'trust' => 'filament.dashboard.pages.trust-activity',
            default => 'filament.dashboard.pages.dashboard',
        };

        return route($route, ['tenant' => $tenant->uuid]);
    }
}
