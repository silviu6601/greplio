<?php

namespace App\Filament\Dashboard\Pages\Location;

use App\Jobs\SyncBusinessTwin;
use App\Models\AiExecution;
use App\Models\BusinessPublicReview;
use App\Models\BusinessTwinRun;
use App\Models\BusinessTwinVersion;
use App\Models\Location;
use App\Models\ProviderPurchase;
use App\Services\BusinessTwin\BusinessTwinSchedule;
use App\Services\BusinessTwin\BusinessTwinService;
use App\Services\BusinessTwin\ProviderFieldMap;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Livewire\Attributes\Url;

/** Diagnostics: what was collected about this business, when, and from where. */
class BusinessTwin extends LocationPage
{
    public const TABS = [
        'overview' => 'Overview', 'json' => 'Business Twin JSON', 'public' => 'Public listing', 'authorized' => 'Connected profile',
        'reviews' => 'Latest reviews', 'history' => 'Pull history', 'tasks' => 'Provider tasks', 'ai' => 'AI runs',
    ];

    public const OPERATIONS = [
        'authorized_profile' => 'Connected profile', 'public_profile' => 'Public listing',
        'public_reviews' => 'Public reviews', 'authorized_reviews' => 'Connected reviews',
        'website_evidence' => 'Website check', 'intelligence' => 'AI analysis', 'review_drafts' => 'Review reply drafts',
    ];

    protected static ?string $slug = 'locations/{location}/business-twin';

    protected string $view = 'filament.dashboard.location.business-twin';

    #[Url]
    public string $tab = 'overview';

    public string $timezone = 'UTC';

    private ?array $twin = null;

    public function mount(int|string|null $location = null): void
    {
        parent::mount($location);
        abort_unless($this->canManage(), 403);
    }

    /** Times are stored in UTC and shown where the reader is. */
    public function when(?string $value): string
    {
        if (! $value) {
            return __('Not yet');
        }
        $zone = in_array($this->timezone, timezone_identifiers_list(), true) ? $this->timezone : 'UTC';

        return Carbon::parse($value)->setTimezone($zone)->isoFormat('lll').($zone === 'UTC' ? ' UTC' : '');
    }

    public function getTitle(): string
    {
        return __('Business Twin');
    }

    public function getSubheading(): ?string
    {
        return __('What I know about your business and when I last updated it.');
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('refresh')->label(__('Refresh now'))->icon('heroicon-o-arrow-path')
                ->visible(fn (): bool => $this->location()->isGoogleConnected())
                ->action(function (): void {
                    abort_unless($this->canManage(), 403);
                    SyncBusinessTwin::dispatch($this->locationId, 'manual');
                    Notification::make()->title(__('Refresh started'))->body(__('Results appear under Pull history.'))->success()->send();
                }),
        ];
    }

    public function business(): Location
    {
        return $this->location();
    }

    /** @return array<string, mixed> */
    public function twin(): array
    {
        if ($this->twin === null) {
            $this->twin = json_decode((string) json_encode(app(BusinessTwinService::class)->json($this->location())), true);

            if (! auth()->user()->isAdmin()) {
                // Customers see where data came from, not which supplier delivered it.
                array_walk_recursive($this->twin, function (mixed &$value, int|string $key): void {
                    if ($key === 'source') {
                        $value = ['dataforseo' => 'public_listing', 'bundle_social' => 'connected_profile'][$value] ?? $value;
                    }
                });
                unset($this->twin['identity']['bundle_social_account_id']);
            }
        }

        return $this->twin;
    }

    /** @return Collection<int, BusinessTwinRun> */
    public function runs(): Collection
    {
        return BusinessTwinRun::query()->where('location_id', $this->locationId)->latest('id')->limit(50)->get();
    }

    /** @return Collection<int, BusinessTwinVersion> */
    public function versions(): Collection
    {
        return BusinessTwinVersion::query()->where('location_id', $this->locationId)->latest('version')->limit(20)->get();
    }

    /** @return Collection<int, BusinessPublicReview> */
    public function latestReviews(): Collection
    {
        return BusinessPublicReview::query()->where('location_id', $this->locationId)->latest('published_at')->limit(100)->get();
    }

    /** @return array<string, mixed> */
    public function authorized(): array
    {
        return (array) $this->location()->profileSnapshots()->where('provider', 'bundle_social')->where('status', '!=', 'failed')
            ->latest('captured_at')->first()?->normalized;
    }

    public function nextCollection(): ?string
    {
        return app(BusinessTwinSchedule::class)->next($this->location())?->toIso8601String();
    }

    /**
     * Which provider fields the newest readings used, kept or could not place.
     *
     * @return array<string, array<int, array{path: string, state: string, maps_to: ?string, returned: string, note: string}>>
     */
    public function mapping(): array
    {
        abort_unless(auth()->user()->isAdmin(), 403);
        $map = app(ProviderFieldMap::class);
        $originals = $this->originals();
        $items = fn (string $operation): array => (array) data_get($originals[$operation], 'tasks.0.result.0.items.0', []);

        return array_filter([
            'Public listing' => $items('public_profile') === [] ? [] : $map->coverage('dataforseo:my_business_info', $items('public_profile')),
            'Public reviews' => $items('public_reviews') === [] ? [] : $map->coverage('dataforseo:reviews', $items('public_reviews')),
            'Connected profile' => $this->authorized() === [] ? [] : $map->coverage('bundle_social:profile', $this->authorized()),
        ]);
    }

    /**
     * The provider's answers exactly as received, for the newest collection of each kind.
     *
     * @return array<string, ?array<string, mixed>>
     */
    public function originals(): array
    {
        $runs = $this->runs()->where('source', 'dataforseo')->whereNotNull('provider_task_id');

        return collect(['public_profile', 'public_reviews'])->mapWithKeys(fn (string $operation): array => [
            // A newer run can reuse a purchase whose answer was not kept, so take the newest answer there is.
            $operation => ProviderPurchase::query()
                ->whereIn('task_id', $runs->where('operation', $operation)->pluck('provider_task_id'))
                ->latest('fetched_at')->latest('id')->get()
                ->map(fn (ProviderPurchase $purchase): mixed => $purchase->envelope())
                ->first(fn (mixed $envelope): bool => $envelope !== null),
        ])->all();
    }

    /** @return array<string, float> provider cost in USD, by task */
    public function costs(): array
    {
        return ProviderPurchase::query()->whereIn('task_id', $this->runs()->pluck('provider_task_id')->filter())
            ->whereNotNull('cost_usd')->pluck('cost_usd', 'task_id')->map(fn (mixed $cost): float => (float) $cost)->all();
    }

    /** @return Collection<int, AiExecution> model runs for this business, newest first */
    public function aiRuns(): Collection
    {
        return AiExecution::query()->where('input_summary->location_id', $this->locationId)->latest('id')->limit(30)->get();
    }

    /** @return array<string, string> opening hours as a person reads them */
    public function hours(mixed $days): array
    {
        $days = (array) $days;

        return collect(['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'])
            ->filter(fn (string $day): bool => isset($days[$day]))
            ->mapWithKeys(fn (string $day): array => [__(ucfirst($day)) => implode(', ', $days[$day])])->all();
    }

    public function duration(BusinessTwinRun $run): ?string
    {
        return $run->completed_at === null ? null
            : trans_choice(':count second|:count seconds', max(0, (int) $run->requested_at->diffInSeconds($run->completed_at, true)));
    }

    public function operation(string $operation): string
    {
        return __(self::OPERATIONS[$operation] ?? $operation);
    }

    public function status(?string $status): string
    {
        return $status === null ? __('Not yet') : __(ucfirst(str_replace('_', ' ', $status)));
    }

    public function show(mixed $value): string
    {
        if ($value === null) {
            return __('Not returned');
        }
        if ($value === '' || $value === []) {
            return __('Empty');
        }

        return is_bool($value) ? ($value ? __('Yes') : __('No')) : (is_scalar($value) ? (string) $value : (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }
}
