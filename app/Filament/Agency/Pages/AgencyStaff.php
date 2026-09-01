<?php

namespace App\Filament\Agency\Pages;

use App\Constants\AgencyRole;
use App\Models\AgencyUserAssignment;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\Agency\AgencyAccessService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\DB;
use UnitEnum;

/**
 * Step 16A — agency staff with restricted client assignment.
 */
class AgencyStaff extends Page implements HasActions
{
    use InteractsWithActions;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUsers;

    protected static string|UnitEnum|null $navigationGroup = 'Agency Management';

    protected static ?int $navigationSort = 3;

    protected string $view = 'filament.agency.pages.agency-staff';

    public string $staffEmail = '';

    public string $staffRole = AgencyRole::AGENCY_MANAGER;

    public bool $staffAllClients = true;

    /** @var array<int, array<int, bool>> */
    public array $scopes = [];

    public static function getNavigationLabel(): string
    {
        return __('Staff');
    }

    public function getTitle(): string
    {
        return __('Agency Staff');
    }

    public function getSubheading(): string|Htmlable|null
    {
        return __('Small role model: owner, manager, analyst. Managers can be restricted to assigned clients.');
    }

    public static function canAccess(): bool
    {
        $user = auth()->user();
        $agency = $user !== null ? app(AgencyAccessService::class)->agencyForUser($user) : null;

        return $agency !== null && app(AgencyAccessService::class)->isOwner($user, $agency);
    }

    /**
     * @return array<string, mixed>
     */
    public function staff(): array
    {
        $user = auth()->user();
        $agency = $user !== null ? app(AgencyAccessService::class)->agencyForUser($user) : null;
        if ($agency === null) {
            return ['staff' => []];
        }

        $assignments = AgencyUserAssignment::query()
            ->where('agency_id', $agency->id)
            ->with('user')
            ->get();
        $tenantIds = app(AgencyAccessService::class)->authorizedTenantIds($user, $agency);

        return [
            'staff' => $assignments->map(fn (AgencyUserAssignment $row): array => [
                'user_id' => (int) $row->user_id,
                'name' => $row->user?->name ?? '',
                'email' => $row->user?->email ?? '',
                'role' => $row->role,
                'all_clients' => (bool) $row->all_clients,
                'scope_tenant_ids' => DB::table('agency_user_tenant_scopes')
                    ->where('agency_id', $agency->id)
                    ->where('user_id', $row->user_id)
                    ->pluck('tenant_id')
                    ->map(fn ($id): int => (int) $id)
                    ->all(),
            ])->all(),
            'client_options' => Tenant::query()->whereIn('id', $tenantIds)->orderBy('name')->get(['id', 'name'])->all(),
        ];
    }

    public function assignStaffAction(): Action
    {
        return Action::make('assignStaff')
            ->label(__('Assign staff member'))
            ->icon('heroicon-o-plus-circle')
            ->action(function (): void {
                $user = auth()->user();
                $agency = $user !== null ? app(AgencyAccessService::class)->agencyForUser($user) : null;
                if ($agency === null || $user === null || trim($this->staffEmail) === '') {
                    Notification::make()->title(__('An email is required.'))->danger()->send();

                    return;
                }

                $staff = User::query()->where('email', trim($this->staffEmail))->first();
                if ($staff === null) {
                    Notification::make()->title(__('No user with that email exists.'))->danger()->send();

                    return;
                }
                if (! in_array($this->staffRole, AgencyRole::ALL, true)) {
                    Notification::make()->title(__('Invalid role.'))->danger()->send();

                    return;
                }

                try {
                    AgencyUserAssignment::query()->updateOrCreate(
                        ['agency_id' => $agency->id, 'user_id' => $staff->id],
                        ['role' => $this->staffRole, 'all_clients' => $this->staffAllClients],
                    );
                    if (! $this->staffAllClients) {
                        DB::table('agency_user_tenant_scopes')
                            ->where('agency_id', $agency->id)
                            ->where('user_id', $staff->id)
                            ->delete();
                    }
                    $this->reset(['staffEmail', 'staffRole', 'staffAllClients']);
                    Notification::make()->title(__('Staff member assigned.'))->success()->send();
                } catch (\Throwable $exception) {
                    Notification::make()->title($exception->getMessage())->danger()->send();
                }
            });
    }

    public function revokeStaffAction(): Action
    {
        return Action::make('revokeStaff')
            ->label(__('Revoke'))
            ->color('danger')
            ->requiresConfirmation()
            ->action(function (array $arguments): void {
                $user = auth()->user();
                $agency = $user !== null ? app(AgencyAccessService::class)->agencyForUser($user) : null;
                if ($agency === null || $user === null) {
                    return;
                }

                AgencyUserAssignment::query()
                    ->where('agency_id', $agency->id)
                    ->where('user_id', (int) ($arguments['user_id'] ?? 0))
                    ->delete();
                DB::table('agency_user_tenant_scopes')
                    ->where('agency_id', $agency->id)
                    ->where('user_id', (int) ($arguments['user_id'] ?? 0))
                    ->delete();
                Notification::make()->title(__('Staff assignment removed.'))->success()->send();
            });
    }

    public function setClientScopeAction(): Action
    {
        return Action::make('setClientScope')
            ->label(__('Save client scope'))
            ->action(function (array $arguments): void {
                $user = auth()->user();
                $agency = $user !== null ? app(AgencyAccessService::class)->agencyForUser($user) : null;
                if ($agency === null || $user === null) {
                    return;
                }

                $staffUserId = (int) ($arguments['user_id'] ?? 0);
                $selected = $this->scopes[$staffUserId] ?? [];
                $tenantIds = array_map('intval', array_keys(array_filter($selected)));
                $assignment = AgencyUserAssignment::query()
                    ->where('agency_id', $agency->id)
                    ->where('user_id', $staffUserId)
                    ->first();
                if ($assignment === null) {
                    return;
                }
                $assignment->update(['all_clients' => false]);

                $authorized = app(AgencyAccessService::class)->authorizedTenantIds($user, $agency);
                $valid = array_values(array_filter($tenantIds, fn (int $id): bool => $authorized->contains($id)));
                DB::table('agency_user_tenant_scopes')
                    ->where('agency_id', $agency->id)
                    ->where('user_id', $staffUserId)
                    ->delete();
                foreach ($valid as $tenantId) {
                    DB::table('agency_user_tenant_scopes')->insert([
                        'agency_id' => $agency->id,
                        'user_id' => $staffUserId,
                        'tenant_id' => $tenantId,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
                Notification::make()->title(__('Client scope saved.'))->success()->send();
            });
    }
}
