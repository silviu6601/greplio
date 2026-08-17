<?php

namespace App\Filament\Dashboard\Resources\Locations\RelationManagers;

use App\Constants\SocialPlatform;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\Locations\LocationResource;
use App\Jobs\Greplio\ReconcileSocialWorkspaceJob;
use App\Models\Location;
use App\Models\SocialConnection;
use App\Models\SocialWorkspace;
use App\Services\Greplio\Access\LocationAccessService;
use App\Services\Greplio\BundleSocial\BundleSocialPortalService;
use App\Services\Greplio\BundleSocial\SocialWorkspaceService;
use App\Services\TenantPermissionService;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

class SocialAccountsRelationManager extends RelationManager
{
    protected static string $relationship = 'socialWorkspaces';

    protected static ?string $title = 'Social Accounts';

    public function table(Table $table): Table
    {
        return $table
            ->heading(__('Social Accounts'))
            ->recordTitleAttribute('name')
            ->columns([
                TextColumn::make('provider_slug')
                    ->label(__('Provider'))
                    ->badge()
                    ->searchable(),
                TextColumn::make('role')
                    ->label(__('Workspace Role'))
                    ->badge(),
                TextColumn::make('status')
                    ->label(__('Workspace Status'))
                    ->badge(),
                TextColumn::make('connections')
                    ->label(__('Platforms'))
                    ->state(function (SocialWorkspace $record): string {
                        return SocialConnection::query()
                            ->where('social_workspace_id', $record->id)
                            ->pluck('provider')
                            ->map(fn (string $provider): string => str($provider)->headline()->toString())
                            ->unique()
                            ->implode(', ');
                    })
                    ->wrap(),
                TextColumn::make('last_reconciled_at')
                    ->label(__('Last Synced'))
                    ->dateTime(config('app.datetime_format'))
                    ->sortable(),
            ])
            ->recordActions([
                Action::make('ensureWorkspace')
                    ->label(__('Ensure Workspace'))
                    ->icon('heroicon-o-square-3-stack-3d')
                    ->action(function (SocialWorkspace $record, SocialWorkspaceService $service): void {
                        $service->ensurePrimaryWorkspace(Location::query()->findOrFail($record->location_id));

                        Notification::make()
                            ->title(__('Workspace ensured.'))
                            ->success()
                            ->send();
                    }),
                Action::make('connectProvider')
                    ->label(__('Connect Provider'))
                    ->icon('heroicon-o-link')
                    ->schema([
                        Select::make('platform')
                            ->label(__('Platform'))
                            ->options([
                                SocialPlatform::GOOGLE_BUSINESS => __('Google Business Profile'),
                            ])
                            ->required(),
                    ])
                    ->action(function (SocialWorkspace $record, array $data, BundleSocialPortalService $service): void {
                        $url = $service->createForWorkspace(
                            $record,
                            LocationResource::getUrl('view', ['record' => Location::query()->findOrFail($record->location_id)]).'?bundle_social_return=1',
                        );

                        Notification::make()
                            ->title(__('Opening provider connection.'))
                            ->success()
                            ->send();

                        $this->redirect($url);
                    }),
                Action::make('reconnectProvider')
                    ->label(__('Reconnect Google'))
                    ->icon('heroicon-o-arrow-path')
                    ->color('warning')
                    ->requiresConfirmation()
                    ->visible(fn (SocialWorkspace $record): bool => SocialConnection::query()
                        ->where('social_workspace_id', $record->id)
                        ->where('provider', SocialPlatform::GOOGLE_BUSINESS)
                        ->whereIn('status', ['disconnected', 'needs_attention'])
                        ->exists())
                    ->action(function (SocialWorkspace $record, BundleSocialPortalService $service): void {
                        $url = $service->createForWorkspace(
                            $record,
                            LocationResource::getUrl('view', ['record' => Location::query()->findOrFail($record->location_id)]).'?bundle_social_return=1',
                        );

                        Notification::make()
                            ->title(__('Opening Google reconnection.'))
                            ->success()
                            ->send();

                        $this->redirect($url);
                    }),
                Action::make('refreshWorkspace')
                    ->label(__('Refresh Provider Truth'))
                    ->icon('heroicon-o-arrow-path')
                    ->action(function (SocialWorkspace $record): void {
                        dispatch(new ReconcileSocialWorkspaceJob($record));

                        Notification::make()
                            ->title(__('Provider refresh queued.'))
                            ->success()
                            ->send();
                    }),
            ]);
    }

    public static function canViewForRecord(Model|Location $ownerRecord, string $pageClass): bool
    {
        /** @var TenantPermissionService $tenantPermissionService */
        $tenantPermissionService = app(TenantPermissionService::class);

        return $ownerRecord->getAttribute('tenant_id') === Filament::getTenant()->getKey()
            && $tenantPermissionService->tenantUserHasPermissionTo(
                Filament::getTenant(),
                auth()->user(),
                TenancyPermissionConstants::PERMISSION_MANAGE_LOCATION_IDENTITIES,
            )
            && app(LocationAccessService::class)->canAccessLocation(auth()->user(), Filament::getTenant(), $ownerRecord);
    }
}
