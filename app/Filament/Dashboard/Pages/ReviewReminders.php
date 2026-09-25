<?php

namespace App\Filament\Dashboard\Pages;

use App\Filament\Dashboard\Support\HasPageHelp;
use App\Filament\Dashboard\Support\LocationScopedDashboardResource;
use App\Models\Location;
use App\Models\ReviewReminder;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\ReviewGrowth\ReviewReminderService;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Collection;
use UnitEnum;

/**
 * Step 40A — Review Reminders: internal staff reminders to ask genuine customers
 * for an honest review. KISS: one row per location, one small edit form.
 */
class ReviewReminders extends Page
{
    use HasPageHelp;

    protected string $pageHelpKey = 'review_reminders';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBellAlert;

    protected static string|UnitEnum|null $navigationGroup = 'Get More Reviews';

    protected static ?int $navigationSort = 20;

    protected static ?string $navigationLabel = 'Review Reminders';

    protected static ?string $title = 'Review Reminders';

    protected string $view = 'filament.dashboard.pages.review-reminders';

    public ?int $editingLocationId = null;

    /** @var array<int, int> */
    public array $recipientUserIds = [];

    /** @var array<int, int> */
    public array $weekdays = ReviewReminder::DEFAULT_WEEKDAYS;

    public string $remindAt = '16:30';

    public bool $useWorkingHours = true;

    public bool $enabled = true;

    public function getSubheading(): string|Htmlable|null
    {
        return $this->subheadingWithHelp(__('Remind your team to ask customers for honest reviews.'));
    }

    public static function canAccess(): bool
    {
        return Filament::getTenant() !== null && LocationScopedDashboardResource::locationIds()->isNotEmpty();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function rows(): array
    {
        $tenant = Filament::getTenant();

        if ($tenant === null) {
            return [];
        }

        $service = app(ReviewReminderService::class);

        return Location::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('id', LocationScopedDashboardResource::locationIds()->all())
            ->orderBy('name')
            ->get()
            ->map(function (Location $location) use ($service): array {
                $responsible = $service->responsibleUsers($location);
                $reminder = $service->settingsFor($location, $responsible->pluck('id')->map(fn ($id): int => (int) $id)->all());
                $recipients = $responsible->isNotEmpty()
                    ? $responsible
                    : User::query()->whereIn('id', (array) $reminder->recipient_user_ids)->get();

                return [
                    'location' => $location,
                    'reminder' => $reminder,
                    'recipients' => $recipients->pluck('name')->all(),
                    'schedule' => $this->scheduleLabel($reminder),
                    'status' => $reminder->enabled ? __('Active') : __('Paused'),
                    'channels' => __('In-app · Email · Mobile'),
                ];
            })
            ->all();
    }

    /**
     * @return array<int, string>
     */
    public function memberOptions(): array
    {
        $tenant = Filament::getTenant();

        if (! $tenant instanceof Tenant) {
            return [];
        }

        /** @var Collection<int, User> $members */
        $members = $tenant->users()->orderBy('name')->get();

        return $members->pluck('name', 'id')->all();
    }

    public function edit(int $locationId): void
    {
        $location = Location::query()->find($locationId);

        if ($location === null) {
            return;
        }

        $service = app(ReviewReminderService::class);
        $reminder = $service->settingsFor($location, $service->responsibleUsers($location)->pluck('id')->map(fn ($id): int => (int) $id)->all());

        $this->editingLocationId = $location->id;
        $this->recipientUserIds = array_map('intval', (array) $reminder->recipient_user_ids);
        $this->weekdays = array_map('intval', (array) $reminder->weekdays);
        $this->remindAt = (string) $reminder->remind_at;
        $this->useWorkingHours = (bool) $reminder->use_working_hours;
        $this->enabled = (bool) $reminder->enabled;
    }

    public function save(): void
    {
        $location = Location::query()->find($this->editingLocationId);

        if ($location === null) {
            return;
        }

        $service = app(ReviewReminderService::class);

        $reminder = ReviewReminder::query()->firstOrNew([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
        ]);

        if ($this->enabled && $this->recipientUserIds === []) {
            Notification::make()
                ->title(__('Choose at least one person to receive this reminder.'))
                ->warning()
                ->send();

            return;
        }

        $reminder->forceFill([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'recipient_user_ids' => array_map('intval', $this->recipientUserIds),
            'weekdays' => array_map('intval', $this->weekdays ?: ReviewReminder::DEFAULT_WEEKDAYS),
            'remind_at' => $this->remindAt,
            'timezone' => $reminder->timezone ?: $service->settingsFor($location)->timezone,
            'use_working_hours' => $this->useWorkingHours,
            'enabled' => $this->enabled,
        ])->save();

        $this->editingLocationId = null;
    }

    public function scheduleLabel(ReviewReminder $reminder): string
    {
        $names = [1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 7 => 'Sun'];
        $days = collect((array) $reminder->weekdays)->map(fn ($day): string => $names[(int) $day] ?? (string) $day)->all();

        return implode('–', array_filter([$days[0] ?? null, end($days) ?: null])).' · '.$reminder->remind_at;
    }
}
