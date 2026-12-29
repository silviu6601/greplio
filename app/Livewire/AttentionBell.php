<?php

namespace App\Livewire;

use App\Models\Location;
use App\Services\LocationAccessService;
use App\Services\OwnerAttention;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/** The header's notifications for the business the page was opened on. */
class AttentionBell extends Component
{
    #[Locked]
    public int $locationId;

    #[On('attention-changed')]
    public function reload(): void {}

    public function render(): View
    {
        $location = Location::query()->find($this->locationId);

        // Removed, or access withdrawn, while the page was open: show nothing rather than fail every refresh.
        if ($location === null || ! app(LocationAccessService::class)->canAccess(auth()->user(), $location)) {
            return view('livewire.attention-bell-unavailable');
        }

        $items = app(OwnerAttention::class)->items($location);

        return view('livewire.attention-bell', [
            'items' => $items,
            'total' => array_sum(array_column($items, 'count')),
            'name' => $location->name,
        ]);
    }
}
