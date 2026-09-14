<?php

namespace App\Filament\Dashboard\Pages;

use App\Constants\LocationGroupType;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Support\HasPageHelp;
use App\Models\Location;
use App\Models\LocationGroup;
use App\Models\User;
use App\Services\Greplio\Access\LocationAccessService;
use App\Services\Greplio\Agency\LocationGroupService;
use App\Services\TenantPermissionService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use UnitEnum;

/**
 * Step 16A — bounded single-layer location grouping (region/district/brand/
 * division) for large single-tenant organizations.
 */
class LocationGroups extends Page implements HasActions
{
    use HasPageHelp;
    use InteractsWithActions;

    protected string $pageHelpKey = 'location_groups';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedMap;

    protected static string|UnitEnum|null $navigationGroup = 'Portfolio';

    protected static ?int $navigationSort = 20;

    protected string $view = 'filament.dashboard.pages.location-groups';

    /**
     * Step 24A.1 — portfolio navigation is only offered to multi-location
     * customers.
     */
    public static function shouldRegisterNavigation(): bool
    {
        $tenant = Filament::getTenant();
        $user = auth()->user();

        if ($tenant === null || $user === null) {
            return false;
        }

        return app(LocationAccessService::class)
            ->accessibleLocationIds($user, $tenant)
            ->count() > 1;
    }

    public string $groupName = '';

    public string $groupType = LocationGroupType::REGION;

    /** @var array<int, int> */
    public array $groupLocationIds = [];

    public ?int $groupRegionalManagerUserId = null;

    public static function getNavigationLabel(): string
    {
        return __('Location Groups');
    }

    public function getTitle(): string
    {
        return __('Location Groups');
    }

    public function getSubheading(): string|Htmlable|null
    {
        return $this->subheadingWithHelp(__('Group locations by region, district, brand, or division and give regional managers access to exactly their group.'));
    }

    public static function canAccess(): bool
    {
        $tenant = Filament::getTenant();
        $user = auth()->user();
        if ($tenant === null || $user === null) {
            return false;
        }

        return app(TenantPermissionService::class)->tenantUserHasPermissionTo(
            $tenant,
            $user,
            TenancyPermissionConstants::PERMISSION_MANAGE_LOCATION_ASSIGNMENTS,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function groups(): array
    {
        $tenant = Filament::getTenant();
        if ($tenant === null) {
            return ['groups' => [], 'locations' => [], 'members' => []];
        }

        $groups = LocationGroup::query()
            ->where('tenant_id', $tenant->id)
            ->with('locations', 'assignedUsers')
            ->orderBy('name')
            ->get();
        $locations = Location::query()->where('tenant_id', $tenant->id)->orderBy('name')->get(['id', 'name']);
        $members = $tenant->users()->orderBy('users.name')->get(['users.id as id', 'users.name', 'users.email']);

        return [
            'groups' => $groups->map(fn (LocationGroup $group): array => [
                'id' => (int) $group->id,
                'name' => $group->name,
                'type' => $group->type,
                'location_ids' => $group->locations->pluck('id')->map(fn ($id): int => (int) $id)->all(),
                'location_names' => $group->locations->pluck('name')->values()->all(),
                'assigned_user_ids' => $group->assignedUsers->pluck('id')->map(fn ($id): int => (int) $id)->all(),
            ])->all(),
            'locations' => $locations->map(fn (Location $location): array => [
                'id' => (int) $location->id,
                'name' => (string) $location->name,
            ])->all(),
            'members' => $members->map(fn (User $member): array => [
                'id' => (int) $member->id,
                'name' => (string) $member->name,
            ])->all(),
        ];
    }

    public function createGroupAction(): Action
    {
        return Action::make('createGroup')
            ->label(__('Create group'))
            ->action(function (): void {
                $tenant = Filament::getTenant();
                $user = auth()->user();
                if ($tenant === null || $user === null || trim($this->groupName) === '') {
                    Notification::make()->title(__('A group name is required.'))->danger()->send();

                    return;
                }

                try {
                    $group = app(LocationGroupService::class)->createGroup($tenant, trim($this->groupName), $this->groupType, $user);
                    if ($this->groupLocationIds !== []) {
                        app(LocationGroupService::class)->setLocations($group, $tenant, $this->groupLocationIds);
                    }
                    if ($this->groupRegionalManagerUserId !== null) {
                        $manager = User::query()->find($this->groupRegionalManagerUserId);
                        if ($manager !== null) {
                            app(LocationGroupService::class)->assignUser($group, $tenant, $manager, $user);
                        }
                    }
                    $this->reset(['groupName', 'groupType', 'groupLocationIds', 'groupRegionalManagerUserId']);
                    Notification::make()->title(__('Location group created.'))->success()->send();
                } catch (\Throwable $exception) {
                    Notification::make()->title($exception->getMessage())->danger()->send();
                }
            });
    }

    public function updateGroupAction(): Action
    {
        return Action::make('updateGroup')
            ->label(__('Update'))
            ->action(function (array $arguments): void {
                $tenant = Filament::getTenant();
                $user = auth()->user();
                $group = LocationGroup::query()->find((int) ($arguments['group_id'] ?? 0));
                if ($tenant === null || $user === null || $group === null) {
                    return;
                }

                try {
                    app(LocationGroupService::class)->setLocations(
                        $group,
                        $tenant,
                        array_map('intval', $arguments['location_ids'] ?? []),
                        $user,
                    );
                    $manager = User::query()->find((int) ($arguments['manager_user_id'] ?? 0));
                    if ($manager !== null) {
                        app(LocationGroupService::class)->assignUser($group, $tenant, $manager, $user);
                    }
                    Notification::make()->title(__('Group updated.'))->success()->send();
                } catch (\Throwable $exception) {
                    Notification::make()->title($exception->getMessage())->danger()->send();
                }
            });
    }
}
