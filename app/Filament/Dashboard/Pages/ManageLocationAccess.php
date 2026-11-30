<?php

namespace App\Filament\Dashboard\Pages;

use App\Constants\LocationAccessLevel;
use App\Models\Location;
use App\Models\User;
use App\Services\LocationAccessService;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;

class ManageLocationAccess extends Page
{
    protected string $view = 'filament.dashboard.pages.manage-location-access';

    protected static ?string $slug = 'locations/{location}/access';

    public int $locationId = 0;

    public ?int $userId = null;

    public string $accessLevel = LocationAccessLevel::MANAGER->value;

    public static function shouldRegisterNavigation(): bool
    {
        return false;
    }

    public function mount(int|string|null $location = null): void
    {
        $this->locationId = (int) $location;
        $this->location();
    }

    public function getTitle(): string
    {
        return __('Manage location access');
    }

    public function getSubheading(): ?string
    {
        return __('Choose who can manage or view this location.');
    }

    /**
     * @return Collection<int, User>
     */
    public function users(): Collection
    {
        $tenant = Filament::getTenant();
        abort_if($tenant === null, 404);

        return $tenant->users()->orderBy('name')->get();
    }

    /**
     * @return Collection<int, User>
     */
    public function assignments(): Collection
    {
        return $this->location()->users()->orderBy('name')->get();
    }

    /**
     * @return array<string, string>
     */
    public function accessLevelOptions(): array
    {
        return collect(LocationAccessLevel::cases())
            ->mapWithKeys(static fn (LocationAccessLevel $level): array => [$level->value => $level->label()])
            ->all();
    }

    public function assignUser(LocationAccessService $locationAccess): void
    {
        $location = $this->location();

        $validated = $this->validate([
            'userId' => ['required', 'integer'],
            'accessLevel' => ['required', Rule::enum(LocationAccessLevel::class)],
        ]);

        $tenant = Filament::getTenant();
        abort_if($tenant === null, 404);

        $user = $tenant->users()->findOrFail($validated['userId']);

        $locationAccess->assign(
            $user,
            $location,
            LocationAccessLevel::from($validated['accessLevel']),
        );

        $this->reset('userId');

        Notification::make()
            ->title(__('Location access updated'))
            ->body(__(':name can now access :location.', ['name' => $user->name, 'location' => $location->name]))
            ->success()
            ->send();
    }

    public function removeAssignment(int $userId, LocationAccessService $locationAccess): void
    {
        $location = $this->location();

        if ($userId === auth()->id()) {
            Notification::make()
                ->title(__('You cannot remove your own access here.'))
                ->warning()
                ->send();

            return;
        }

        $user = $location->users()->findOrFail($userId);
        $locationAccess->revoke($user, $location);

        Notification::make()
            ->title(__('Location access removed'))
            ->body(__(':name no longer has direct access to :location.', ['name' => $user->name, 'location' => $location->name]))
            ->success()
            ->send();
    }

    public function location(): Location
    {
        $tenant = Filament::getTenant();
        abort_if($tenant === null, 404);

        $location = $tenant->locations()->findOrFail($this->locationId);
        abort_unless(app(LocationAccessService::class)->canManageAssignments(auth()->user(), $tenant), 403);

        return $location;
    }

    public function dashboardUrl(): string
    {
        return Dashboard::getUrl([], true, 'dashboard', Filament::getTenant());
    }
}
