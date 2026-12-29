<?php

namespace App\Filament\Dashboard\Pages\Location;

use App\Models\Location;
use App\Services\ContinuousIntelligence\ContinuousIntelligenceService;
use App\Services\LocationAccessService;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Livewire\Attributes\Locked;

/** A read screen about one business. The business is fixed when the page opens. */
abstract class LocationPage extends Page
{
    #[Locked]
    public int $locationId;

    /** @var ?array<string, mixed> */
    private ?array $check = null;

    private bool $checkRead = false;

    /** Loaded and authorized once per request; Livewire does not carry it between requests. */
    private ?Location $resolved = null;

    public static function shouldRegisterNavigation(): bool
    {
        return false;
    }

    public function mount(int|string|null $location = null): void
    {
        $this->locationId = (int) $location;
        $this->location();
    }

    protected function location(): Location
    {
        if ($this->resolved !== null) {
            return $this->resolved;
        }
        $tenant = Filament::getTenant();
        abort_if($tenant === null, 404);
        $location = Location::query()->where('tenant_id', $tenant->id)->findOrFail($this->locationId);
        abort_unless(app(LocationAccessService::class)->canAccess(auth()->user(), $location), 403);

        return $this->resolved = $location;
    }

    public function canManage(): bool
    {
        return app(LocationAccessService::class)->canManage(auth()->user(), $this->location());
    }

    public function analysisLinked(): bool
    {
        return app(ContinuousIntelligenceService::class)->sourceReport($this->location()) !== null;
    }

    /** @return ?array<string, mixed> the newest check's result */
    protected function check(): ?array
    {
        if (! $this->checkRead) {
            $this->check = app(ContinuousIntelligenceService::class)->latest($this->location());
            $this->checkRead = true;
        }

        return $this->check;
    }

    /** @return array<string, mixed> what was observed about this business */
    protected function observation(): array
    {
        return (array) ($this->check()['observation'] ?? []);
    }
}
