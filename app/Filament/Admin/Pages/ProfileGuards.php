<?php

namespace App\Filament\Admin\Pages;

use App\Models\Location;
use App\Services\ProfileGuard\ProfileGuardService;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Collection;

class ProfileGuards extends Page
{
    protected string $view = 'filament.admin.pages.profile-guards';

    protected static ?string $navigationLabel = 'Profile Guard';

    protected static ?int $navigationSort = 5;

    public static function getNavigationGroup(): ?string
    {
        return __('AI');
    }

    public static function canAccess(): bool
    {
        return (bool) auth()->user()?->isAdmin();
    }

    public function getSubheading(): ?string
    {
        return __('Read-only policy, integrity, provider-capability and unexpected-change monitoring.');
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    public function locations(): Collection
    {
        return Location::query()
            ->with(['tenant', 'businessAiState'])
            ->whereNotNull('google_location_id')
            ->orderBy('name')
            ->get()
            ->map(fn (Location $location): array => [
                'location' => $location,
                'state' => $location->businessAiState,
                'scan' => $location->profileGuardScans()->latest('id')->first(),
            ]);
    }

    public function requestScan(int $locationId): void
    {
        abort_unless(auth()->user()?->isAdmin(), 403);

        try {
            app(ProfileGuardService::class)->request(Location::query()->findOrFail($locationId), 'admin');
            Notification::make()->title(__('Profile Guard scan queued'))->success()->send();
        } catch (\Throwable $exception) {
            Notification::make()->title(__('Scan could not start'))->body($exception->getMessage())->danger()->send();
        }
    }
}
