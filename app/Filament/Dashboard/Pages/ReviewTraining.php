<?php

namespace App\Filament\Dashboard\Pages;

use App\Filament\Dashboard\Support\HasPageHelp;
use App\Filament\Dashboard\Support\LocationScopedDashboardResource;
use App\Models\Location;
use App\Models\ReviewTraining as ReviewTrainingModel;
use App\Models\Tenant;
use App\Services\Greplio\ReviewGrowth\ReviewTrainingService;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use UnitEnum;

/**
 * Step 40A — Review Training: a short, AI-written module that teaches a team when
 * and how to ask for honest reviews. Generation is off render and always passes
 * the deterministic compliance gate.
 */
class ReviewTraining extends Page
{
    use HasPageHelp;

    protected string $pageHelpKey = 'review_training';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedAcademicCap;

    protected static string|UnitEnum|null $navigationGroup = 'Get More Reviews';

    protected static ?int $navigationSort = 21;

    protected static ?string $navigationLabel = 'Review Training';

    protected static ?string $title = 'Review Training';

    protected string $view = 'filament.dashboard.pages.review-training';

    public ?int $selectedLocationId = null;

    public function getSubheading(): string|Htmlable|null
    {
        return $this->subheadingWithHelp(__('Teach your team when and how to ask for honest reviews.'));
    }

    public static function canAccess(): bool
    {
        return Filament::getTenant() !== null && LocationScopedDashboardResource::locationIds()->isNotEmpty();
    }

    public function mount(): void
    {
        $this->selectedLocationId ??= LocationScopedDashboardResource::locationIds()->first();
    }

    /**
     * @return array<int, string>
     */
    public function locationOptions(): array
    {
        $tenant = Filament::getTenant();

        if (! $tenant instanceof Tenant) {
            return [];
        }

        return Location::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('id', LocationScopedDashboardResource::locationIds()->all())
            ->orderBy('name')
            ->pluck('name', 'id')
            ->all();
    }

    public function location(): ?Location
    {
        /** @var Location|null $location */
        $location = $this->selectedLocationId === null ? null : Location::query()->find($this->selectedLocationId);

        return $location;
    }

    public function training(): ?ReviewTrainingModel
    {
        $location = $this->location();

        if ($location === null) {
            return null;
        }

        return ReviewTrainingModel::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->first();
    }

    /** Explicit, user-requested generation — never on render. */
    public function generate(bool $force = false): void
    {
        $location = $this->location();

        if ($location === null) {
            return;
        }

        app(ReviewTrainingService::class)->generate($location, $force);

        Notification::make()->title(__('Training refreshed.'))->success()->send();
    }

    public function markCompleted(): void
    {
        $training = $this->training();
        $user = auth()->user();

        if ($training === null || $user === null) {
            return;
        }

        app(ReviewTrainingService::class)->markCompleted($training, $user);

        Notification::make()->title(__('Training marked as complete.'))->success()->send();
    }

    public function trainingUrl(): ?string
    {
        $location = $this->location();

        return $location === null ? null : ReviewTrainingService::trainingUrl($location);
    }

    public function hasQrAsset(): bool
    {
        $location = $this->location();

        return $location !== null && app(ReviewTrainingService::class)->factsFor($location)['has_qr_asset'];
    }

    public function qrUrl(): ?string
    {
        $location = $this->location();

        return $location === null ? null : ReviewTrainingService::qrUrl($location);
    }
}
