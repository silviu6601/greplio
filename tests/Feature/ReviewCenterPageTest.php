<?php

namespace Tests\Feature;

use App\Filament\Dashboard\Pages\ReviewCenter;
use App\Models\BusinessReview;
use App\Models\Location;
use App\Models\Tenant;
use App\Services\LocationAccessService;
use Filament\Facades\Filament;
use Illuminate\Support\Str;
use Livewire\Livewire;

class ReviewCenterPageTest extends FeatureTest
{
    /** @var array<int, int> */
    private array $cleanupTenants = [];

    protected function tearDown(): void
    {
        if ($this->cleanupTenants !== []) {
            BusinessReview::query()->whereIn('tenant_id', $this->cleanupTenants)->forceDelete();
            Location::query()->whereIn('tenant_id', $this->cleanupTenants)->delete();
            Tenant::query()->whereIn('id', $this->cleanupTenants)->delete();
        }

        parent::tearDown();
    }

    public function test_authorized_customer_sees_review_inbox_without_publishing_claim(): void
    {
        $tenant = $this->createTenant();
        $this->cleanupTenants[] = (int) $tenant->getKey();
        $user = $this->createUser($tenant);
        $this->giveTenantRole($tenant, $user, 'admin');
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Harbor & Bean',
            'bundle_team_id' => 'team-'.Str::uuid(),
            'google_account_id' => 'account-1',
            'google_location_id' => 'accounts/1/locations/2',
            'google_connection_status' => 'connected',
            'google_connected_at' => now(),
        ]);
        app(LocationAccessService::class)->assign($user, $location);
        BusinessReview::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 2,
            'text' => 'The appointment started much later than promised.',
            'review_created_at' => now()->subDay(),
            'reply_status' => 'unanswered',
        ]);

        Livewire::test(ReviewCenter::class, ['location' => $location->id])
            ->assertSee('Review center')
            ->assertSee('The appointment started much later than promised.')
            ->assertSee('Prepare reply')
            ->assertSee('Nothing is published automatically.');
    }
}
