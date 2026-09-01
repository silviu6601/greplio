<?php

namespace App\Filament\Agency\Pages;

use App\Models\AgencyTenant;
use App\Models\Tenant;
use App\Services\Greplio\Agency\AgencyAccessService;
use App\Services\Greplio\Agency\AgencyRelationshipService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use UnitEnum;

/**
 * Step 16A — agency client relationships (link/revoke).
 *
 * Linking an existing tenant requires tenant-owner authorization; revocation
 * removes agency access only, never client data or billing.
 */
class AgencyClients extends Page implements HasActions
{
    use InteractsWithActions;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBuildingOffice2;

    protected static string|UnitEnum|null $navigationGroup = 'Agency Management';

    protected static ?int $navigationSort = 2;

    protected string $view = 'filament.agency.pages.agency-clients';

    public string $tenantUuid = '';

    public ?string $displayNameOverride = null;

    public static function getNavigationLabel(): string
    {
        return __('Clients');
    }

    public function getTitle(): string
    {
        return __('Agency Clients');
    }

    public function getSubheading(): string|Htmlable|null
    {
        return __('Link or revoke managed client tenants. Each client tenant remains an isolated business-data boundary.');
    }

    public static function canAccess(): bool
    {
        $user = auth()->user();
        $agency = $user !== null ? app(AgencyAccessService::class)->agencyForUser($user) : null;

        return $agency !== null && app(AgencyAccessService::class)->canManage($user, $agency);
    }

    /**
     * @return array<string, mixed>
     */
    public function relationships(): array
    {
        $user = auth()->user();
        $agency = $user !== null ? app(AgencyAccessService::class)->agencyForUser($user) : null;
        if ($agency === null) {
            return ['relationships' => []];
        }

        $relationships = app(AgencyRelationshipService::class)->clientsFor($agency);

        return [
            'relationships' => array_map(fn (AgencyTenant $row): array => [
                'tenant_id' => (int) $row->tenant_id,
                'tenant_uuid' => $row->tenant?->uuid,
                'name' => (string) ($row->display_name_override ?? $row->tenant?->name ?? ''),
                'status' => $row->status,
                'managed_since' => $row->managed_since?->toDateString(),
                'relationship_type' => $row->relationship_type,
            ], $relationships),
        ];
    }

    public function linkClientAction(): Action
    {
        return Action::make('linkClient')
            ->label(__('Link client tenant'))
            ->icon('heroicon-o-plus-circle')
            ->action(function (): void {
                $user = auth()->user();
                $agency = $user !== null ? app(AgencyAccessService::class)->agencyForUser($user) : null;
                if ($agency === null || $user === null || trim($this->tenantUuid) === '') {
                    Notification::make()->title(__('A tenant UUID is required.'))->danger()->send();

                    return;
                }

                $tenant = Tenant::query()->where('uuid', trim($this->tenantUuid))->first();
                if ($tenant === null) {
                    Notification::make()->title(__('Tenant not found.'))->danger()->send();

                    return;
                }

                try {
                    app(AgencyRelationshipService::class)->linkClient(
                        $agency,
                        $tenant,
                        $user,
                        $this->displayNameOverride !== '' ? $this->displayNameOverride : null,
                    );
                    $this->reset(['tenantUuid', 'displayNameOverride']);
                    Notification::make()->title(__('Client linked.'))->success()->send();
                } catch (\Throwable $exception) {
                    Notification::make()->title($exception->getMessage())->danger()->send();
                }
            });
    }

    public function revokeClientAction(): Action
    {
        return Action::make('revokeClient')
            ->label(__('Revoke'))
            ->color('danger')
            ->requiresConfirmation()
            ->action(function (array $arguments): void {
                $user = auth()->user();
                $agency = $user !== null ? app(AgencyAccessService::class)->agencyForUser($user) : null;
                $tenant = Tenant::query()->find((int) ($arguments['tenant_id'] ?? 0));
                if ($agency === null || $user === null || $tenant === null) {
                    return;
                }

                app(AgencyRelationshipService::class)->revokeClient($agency, $tenant, $user);
                Notification::make()->title(__('Agency access revoked; client data and billing remain intact.'))->success()->send();
            });
    }
}
