<?php

namespace App\Livewire;

use App\Models\Location;
use App\Models\User;
use App\Services\BusinessTwin\ServiceInventoryService;
use App\Services\LocationAccessService;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;

/** The owner's one list of offered services, shared with the Business Twin. */
class ServiceInventory extends Component
{
    #[Locked]
    public int $locationId;

    public string $newService = '';

    public function confirm(string $name): void
    {
        $this->run(fn (ServiceInventoryService $service, Location $location, User $user) => $service->confirm($location, $user, $name), __('Saved. I prepared the Google profile change for you to review.'));
    }

    public function decline(string $name): void
    {
        $this->run(fn (ServiceInventoryService $service, Location $location) => $service->decline($location, $name), __('Saved. I will not suggest it again.'));
    }

    public function unsure(string $name): void
    {
        $this->run(fn (ServiceInventoryService $service, Location $location) => $service->unsure($location, $name), __('Saved. I will ask you again later.'));
    }

    public function add(): void
    {
        $name = trim($this->newService);
        if ($name === '') {
            return;
        }
        $this->run(fn (ServiceInventoryService $service, Location $location, User $user) => $service->add($location, $user, $name), __('Added to your services.'));
        $this->newService = '';
    }

    public function render(ServiceInventoryService $service): View
    {
        $location = $this->location();

        return view('livewire.service-inventory', [
            'location' => $location,
            'sections' => $service->sections($location),
            'canManage' => app(LocationAccessService::class)->canManage(auth()->user(), $location),
        ]);
    }

    private function run(callable $action, string $message): void
    {
        $location = $this->location();
        abort_unless(app(LocationAccessService::class)->canManage(auth()->user(), $location), 403);
        $action(app(ServiceInventoryService::class), $location, auth()->user());
        Notification::make()->title($message)->success()->send();
    }

    private function location(): Location
    {
        $tenant = Filament::getTenant();
        abort_if($tenant === null, 404);

        return Location::query()->where('tenant_id', $tenant->id)->findOrFail($this->locationId);
    }
}
