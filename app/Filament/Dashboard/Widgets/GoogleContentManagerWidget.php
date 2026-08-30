<?php

namespace App\Filament\Dashboard\Widgets;

use App\Filament\Dashboard\Resources\GooglePosts\GooglePostResource;
use App\Filament\Dashboard\Resources\Locations\LocationResource;
use App\Models\LocationSeoSuggestion;
use App\Models\Tenant;
use App\Services\Greplio\Access\LocationAccessService;
use App\Services\Greplio\BundleGooglePostPublisher;
use App\Services\Greplio\GoogleContentManagerDecisionService;
use Filament\Facades\Filament;
use Filament\Widgets\Widget;

class GoogleContentManagerWidget extends Widget
{
    protected string $view = 'filament.dashboard.widgets.google-content-manager-widget';

    protected int|string|array $columnSpan = 'full';

    protected static bool $isLazy = false;

    protected ?string $pollingInterval = null;

    /**
     * @return array<string, mixed>
     */
    public function briefing(): array
    {
        $tenant = Filament::getTenant();
        $user = auth()->user();

        if ($tenant === null || $user === null) {
            return [];
        }

        $locationIds = app(LocationAccessService::class)
            ->accessibleLocationIds($user, $tenant)
            ->map(fn (int|string $id): int => (int) $id)
            ->values()
            ->all();

        return app(GoogleContentManagerDecisionService::class)->briefFor($tenant, $user, $locationIds);
    }

    /**
     * Deep link into the existing Google Posts create flow for a suggestion.
     *
     * @param  array<string, mixed>  $candidate
     */
    public function createFromSuggestionUrl(array $candidate, ?Tenant $tenant = null): ?string
    {
        $tenant ??= Filament::getTenant();

        if ($tenant === null || ! isset($candidate['candidate_id'])) {
            return null;
        }

        return GooglePostResource::getUrl('create', ['suggestion_id' => $candidate['candidate_id']], true, 'dashboard', tenant: $tenant);
    }

    /**
     * Link to an existing ready Google Post draft when one covers the need.
     *
     * @param  array<string, mixed>  $decision
     */
    public function existingDraftUrl(array $decision, ?Tenant $tenant = null): ?string
    {
        $tenant ??= Filament::getTenant();

        if (! $tenant instanceof Tenant) {
            return null;
        }

        $locationId = $decision['location_id'] ?? null;

        if ($locationId === null) {
            return null;
        }

        $draft = LocationSeoSuggestion::query()
            ->where('tenant_id', $tenant->id)
            ->where('location_id', $locationId)
            ->where('publish_status', BundleGooglePostPublisher::STATUS_READY)
            ->orderByDesc('id')
            ->first();

        if ($draft === null) {
            return null;
        }

        return GooglePostResource::getUrl('edit', ['record' => $draft->getKey()], true, 'dashboard', tenant: $tenant);
    }

    public function googlePostsUrl(?Tenant $tenant = null): ?string
    {
        $tenant ??= Filament::getTenant();

        if ($tenant === null) {
            return null;
        }

        return GooglePostResource::getUrl('index', [], true, 'dashboard', tenant: $tenant);
    }

    /**
     * Needs-you destination: connection items link to Locations, everything
     * else stays in the Google Posts workspace.
     *
     * @param  array<string, mixed>  $item
     */
    public function needsYouUrl(array $item, ?Tenant $tenant = null): ?string
    {
        $tenant ??= Filament::getTenant();

        if ($tenant === null) {
            return null;
        }

        if (($item['key'] ?? null) === 'connection_required') {
            return LocationResource::getUrl('index', [], true, 'dashboard', tenant: $tenant);
        }

        return $this->googlePostsUrl($tenant);
    }

    public static function canView(): bool
    {
        return Filament::getTenant() !== null
            && auth()->user()?->canAccessTenant(Filament::getTenant()) === true;
    }
}
