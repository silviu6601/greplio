<?php

namespace App\Filament\Dashboard\Resources\SocialDestinations\Pages;

use App\Constants\SocialPlatform;
use App\Filament\Dashboard\Resources\SocialDestinations\SocialDestinationResource;
use App\Filament\Dashboard\Support\HasPageHelp;
use App\Jobs\Greplio\ReconcileSocialWorkspaceJob;
use App\Models\Location;
use App\Models\SocialWorkspace;
use App\Models\Tenant;
use App\Services\Greplio\BundleSocial\SocialConnectionService;
use App\Services\Greplio\BundleSocial\SocialWorkspaceService;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Cache;

class ListSocialDestinations extends ListRecords
{
    use HasPageHelp;

    protected string $pageHelpKey = 'social_accounts';

    protected static string $resource = SocialDestinationResource::class;

    public function mount(): void
    {
        $tenant = Filament::getTenant();

        if ($tenant === null || ! request()->boolean('bundle_social_return')) {
            return;
        }

        $tenantId = (int) $tenant->getKey();
        $cacheKey = 'greplio:bundle-social:return:'.$tenantId;

        if (! Cache::add($cacheKey, true, now()->addMinutes(5))) {
            return;
        }

        $workspaces = SocialWorkspace::query()
            ->where('tenant_id', $tenantId)
            ->whereNotNull('external_team_id')
            ->get();

        foreach ($workspaces as $workspace) {
            dispatch(new ReconcileSocialWorkspaceJob($workspace));
        }
    }

    public function getTitle(): string
    {
        return __('Social Accounts');
    }

    public function getSubheading(): string|Htmlable|null
    {
        return $this->subheadingWithHelp(__('Connect provider accounts, discover destinations, and map them to Greplio locations.'));
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('connectProvider')
                ->label(__('Connect provider account'))
                ->icon('heroicon-o-link')
                ->schema([
                    Select::make('location_id')
                        ->label(__('Workspace Location'))
                        ->options(function (): array {
                            $tenant = Tenant::query()->findOrFail(Filament::getTenant()->getKey());

                            return $tenant->locations()
                                ->where('status', 'active')
                                ->orderBy('name')
                                ->pluck('name', 'id')
                                ->all();
                        })
                        ->required()
                        ->searchable(),
                    Select::make('platform')
                        ->label(__('Platform'))
                        ->options([
                            SocialPlatform::GOOGLE_BUSINESS => __('Google Business Profile'),
                        ])
                        ->required(),
                ])
                ->action(function (array $data): void {
                    $location = Location::query()->findOrFail($data['location_id']);
                    $workspace = app(SocialWorkspaceService::class)->ensurePrimaryWorkspace($location);
                    $url = app(SocialConnectionService::class)->createPortalLink(
                        $workspace,
                        $data['platform'],
                        SocialDestinationResource::getUrl('index').'?bundle_social_return=1',
                    );

                    Notification::make()
                        ->title(__('Opening provider connection.'))
                        ->success()
                        ->send();

                    $this->redirect($url);
                }),
            Action::make('reconcileAll')
                ->label(__('Refresh provider truth'))
                ->icon('heroicon-o-arrow-path')
                ->requiresConfirmation()
                ->action(function (): void {
                    $workspaces = SocialWorkspace::query()
                        ->where('tenant_id', Filament::getTenant()->getKey())
                        ->whereNotNull('external_team_id')
                        ->get();

                    foreach ($workspaces as $workspace) {
                        dispatch(new ReconcileSocialWorkspaceJob($workspace));
                    }

                    Notification::make()
                        ->title(__('Provider reconciliation queued.'))
                        ->success()
                        ->send();
                }),
        ];
    }
}
