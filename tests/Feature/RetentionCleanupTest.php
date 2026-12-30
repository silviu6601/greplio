<?php

namespace Tests\Feature;

use App\Constants\GoogleConnectionStatus;
use App\Filament\Admin\Pages\BusinessManagers;
use App\Models\BusinessPublicReview;
use App\Models\BusinessReview;
use App\Models\Location;
use App\Services\ProfileOptimization\ProfileRetentionService;
use Livewire\Livewire;

class RetentionCleanupTest extends FeatureTest
{
    private function location(GoogleConnectionStatus $status): Location
    {
        $location = Location::factory()->create(['tenant_id' => $this->createTenant()->id]);
        $location->forceFill(['google_connection_status' => $status->value, 'google_location_id' => 'g-'.$location->id, 'google_location_name' => 'Demo', 'google_location_address' => 'Main Street'])->save();
        BusinessReview::factory()->create(['tenant_id' => $location->tenant_id, 'location_id' => $location->id, 'provider' => 'bundle_social', 'last_synced_at' => now()]);
        BusinessPublicReview::query()->create(['tenant_id' => $location->tenant_id, 'location_id' => $location->id, 'review_id' => 'p-'.$location->id, 'observed_at' => now()]);

        return $location;
    }

    public function test_disconnect_removes_connected_content_and_keeps_public_observations(): void
    {
        $location = $this->location(GoogleConnectionStatus::CONNECTED);
        $other = $this->location(GoogleConnectionStatus::CONNECTED);

        app(ProfileRetentionService::class)->purgeDisconnectedLocation($location);

        $this->assertSame(0, BusinessReview::withTrashed()->where('location_id', $location->id)->count());
        $this->assertSame(['Demo', 'g-'.$location->id], [$location->refresh()->google_location_name, $location->google_location_id]);
        $this->assertSame(1, BusinessPublicReview::query()->where('location_id', $location->id)->count());
        // Another workspace's location is untouched.
        $this->assertSame(1, BusinessReview::query()->where('location_id', $other->id)->count());
    }

    public function test_the_inventory_changes_nothing_unless_asked_to(): void
    {
        $gone = $this->location(GoogleConnectionStatus::NOT_CONNECTED);
        $connected = $this->location(GoogleConnectionStatus::CONNECTED);

        $this->artisan('data-retention:inventory')->expectsOutputToContain('Dry run: nothing was changed.')->assertSuccessful();
        $this->assertSame(1, BusinessReview::query()->where('location_id', $gone->id)->count());

        $this->artisan('data-retention:inventory --apply')->assertSuccessful();
        $this->assertSame(0, BusinessReview::query()->where('location_id', $gone->id)->count());
        $this->assertSame(1, BusinessReview::query()->where('location_id', $connected->id)->count());
    }

    public function test_original_provider_answers_are_for_administrators_only(): void
    {
        $location = $this->location(GoogleConnectionStatus::CONNECTED);
        $admin = $this->createAdminUser();

        $this->actingAs($admin);
        Livewire::test(BusinessManagers::class)->call('downloadOriginals', $location->id)->assertFileDownloaded("business-twin-originals-{$location->id}.json");

        $this->actingAs($this->createUser($location->tenant));
        $this->assertFalse(BusinessManagers::canAccess());
    }
}
