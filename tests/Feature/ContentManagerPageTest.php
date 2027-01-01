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
use App\Services\OwnerAttention;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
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

    public function test_owner_edit_reload_and_private_approval_persist_without_an_external_request(): void
    {
        $tenant = $this->createTenant();
        $this->cleanupTenants[] = (int) $tenant->getKey();
        $user = $this->createUser($tenant);
        $this->giveTenantRole($tenant, $user, 'admin');
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);
        $location = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'QA Content Business']);
        app(LocationAccessService::class)->assign($user, $location);
        $item = BusinessContentItem::query()->create([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'content_type' => 'gbp_post',
            'status' => 'awaiting_approval',
            'title' => 'Questions to ask about Water Heater Repair',
            'summary' => 'A useful headline',
            'body' => 'Original text.',
            'draft' => ['headline' => 'A useful headline', 'body' => 'Original text.', 'call_to_action' => 'Contact us'],
            'evidence' => [
                'prepared_reason' => 'Prepared because water heater repair is one of your confirmed services and is relevant to local searches.',
                'intended_publish_date' => '2027-01-04',
            ],
            'content_hash' => hash('sha256', 'original'),
            'dedupe_key' => 'content-edit-1',
        ]);
        Http::fake();

        Livewire::test(ContentManager::class, ['location' => $location->id])
            ->assertSee('Why I prepared it')
            ->assertSee('Prepared because water heater repair')
            ->assertSee('Jan 4, 2027')
            ->call('updateContent', $item->id, [
                'headline' => 'Edited headline',
                'body' => 'Edited and saved text.',
                'call_to_action' => 'Contact the business',
            ]);

        $this->assertSame('Edited and saved text.', $item->refresh()->body);
        $this->assertSame(2, $item->proposal_version);
        $this->assertSame('awaiting_approval', $item->status);

        Livewire::test(ContentManager::class, ['location' => $location->id])
            ->assertSee('Edited and saved text.')
            ->call('approve', $item->id);

        $this->assertSame('approved', $item->refresh()->status);
        $this->assertNotNull($item->approved_at);
        Http::assertNothingSent();
    }

    public function test_owner_decline_resolves_the_content_notification_and_keeps_the_draft_closed(): void
    {
        $tenant = $this->createTenant();
        $this->cleanupTenants[] = (int) $tenant->getKey();
        $user = $this->createUser($tenant);
        $this->giveTenantRole($tenant, $user, 'admin');
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);
        $location = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'QA Content Business']);
        app(LocationAccessService::class)->assign($user, $location);
        $item = BusinessContentItem::query()->create([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'content_type' => 'gbp_post',
            'status' => 'awaiting_approval',
            'title' => 'Useful planned post',
            'body' => 'Text.',
            'draft' => ['headline' => 'Useful planned post', 'body' => 'Text.'],
            'content_hash' => hash('sha256', 'decline'),
            'dedupe_key' => 'content-decline-1',
        ]);
        $attention = app(OwnerAttention::class)->items($location);
        $this->assertTrue(collect($attention)->contains(fn (array $row): bool => str_contains($row['url'], 'content='.$item->id)));

        Livewire::test(ContentManager::class, ['location' => $location->id])->call('reject', $item->id);

        $this->assertSame('rejected', $item->refresh()->status);
        $this->assertFalse(collect(app(OwnerAttention::class)->items($location))
            ->contains(fn (array $row): bool => str_contains($row['url'], 'content='.$item->id)));
    }
}
