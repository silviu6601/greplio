<?php

namespace Tests\Feature;

use App\Filament\Dashboard\Pages\ContentManager;
use App\Models\BusinessAssessment;
use App\Models\BusinessContentItem;
use App\Models\BusinessGrowthPlan;
use App\Models\Location;
use App\Models\ProfileSnapshot;
use App\Models\Tenant;
use App\Services\LocationAccessService;
use Filament\Facades\Filament;
use Illuminate\Support\Str;
use Livewire\Livewire;

class ContentManagerPageTest extends FeatureTest
{
    /** @var array<int, int> */
    private array $cleanupTenants = [];

    protected function tearDown(): void
    {
        if ($this->cleanupTenants !== []) {
            BusinessContentItem::query()->whereIn('tenant_id', $this->cleanupTenants)->delete();
            BusinessGrowthPlan::query()->whereIn('tenant_id', $this->cleanupTenants)->delete();
            BusinessAssessment::query()->whereIn('tenant_id', $this->cleanupTenants)->delete();
            ProfileSnapshot::query()->whereIn('tenant_id', $this->cleanupTenants)->delete();
            Location::query()->whereIn('tenant_id', $this->cleanupTenants)->delete();
            Tenant::query()->whereIn('id', $this->cleanupTenants)->delete();
        }

        parent::tearDown();
    }

    public function test_authorized_customer_sees_reviewable_content_without_publishing_claim(): void
    {
        $tenant = $this->createTenant();
        $this->cleanupTenants[] = (int) $tenant->getKey();
        $user = $this->createUser($tenant);
        $this->giveTenantRole($tenant, $user, 'admin');
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        $location = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Harbor & Bean']);
        app(LocationAccessService::class)->assign($user, $location);
        $assessment = BusinessAssessment::factory()->create(['tenant_id' => $tenant->id, 'location_id' => $location->id]);
        BusinessGrowthPlan::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'business_assessment_id' => $assessment->id,
            'status' => 'active',
        ]);
        ProfileSnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'provider' => 'bundle_social',
            'status' => 'completed',
            'normalized' => [
                'business_name' => 'Harbor & Bean',
                'primary_category' => ['name' => 'categories/gcid:coffee_shop', 'displayName' => 'Coffee shop'],
                'address' => ['regionCode' => 'US', 'locality' => 'Chicago'],
                'service_items' => [],
            ],
            'expires_at' => now()->addDay(),
        ]);
        BusinessContentItem::query()->create([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'content_type' => 'gbp_post',
            'status' => 'awaiting_approval',
            'title' => 'What to know before a water heater replacement',
            'summary' => 'A useful local post.',
            'body' => 'A useful local post for customers.',
            'draft' => ['headline' => 'Water heater post', 'body' => 'A useful local post for customers.', 'call_to_action' => 'Contact us'],
            'content_hash' => 'hash',
            'dedupe_key' => 'content-page-1',
        ]);

        Livewire::test(ContentManager::class, ['location' => $location->id])
            ->assertSee('Posts &amp; Calendar', false)
            ->assertSee('A useful local post for customers.')
            ->assertSee('Approve')
            ->assertSee('External publishing is not available yet, so nothing can leave Greplio.');
    }
}
