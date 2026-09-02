<?php

namespace Tests\Feature;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\LocationGroups;
use App\Filament\Dashboard\Pages\PlanAndUsage;
use App\Filament\Dashboard\Pages\SetupGoLive;
use App\Filament\Dashboard\Resources\CustomerDataConnections\CustomerDataConnectionResource;
use App\Models\Tenant;
use App\Models\User;
use App\Services\TenantPermissionService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;

/**
 * Step 19A — customer-facing regression for bugs reproduced during the full
 * product sweep, rendered through the real Filament dashboard route path.
 */
class GreplioCustomerPageRegressionStep19ATest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Mail::fake();
    }

    private function adminFor(Tenant $tenant): User
    {
        $user = User::factory()->create();
        $tenant->users()->attach($user);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);

        return $user;
    }

    private function panelFor(Tenant $tenant, User $user): void
    {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);
    }

    public function test_customer_data_connections_page_renders_after_namespace_fix(): void
    {
        $tenant = $this->createTenant();
        $user = $this->adminFor($tenant);
        $this->panelFor($tenant, $user);

        $url = CustomerDataConnectionResource::getUrl('index', [], true, 'dashboard', tenant: $tenant);
        $response = $this->get($url);

        $response->assertOk();
        $html = (string) $response->getContent();
        $this->assertStringContainsString('Customer Data Sources', $html);
        $this->assertStringNotContainsString('Class "Filament\\Tables\\Actions\\Action" not found', $html);
        $this->assertStringNotContainsString('Undefined constant', $html);
    }

    public function test_location_groups_page_renders_with_team_members(): void
    {
        $tenant = $this->createTenant();
        $user = $this->adminFor($tenant);
        $this->adminFor($tenant);
        $this->panelFor($tenant, $user);

        $response = $this->get(LocationGroups::getUrl([], true, 'dashboard', tenant: $tenant));

        $response->assertOk();
        $html = (string) $response->getContent();
        $this->assertStringContainsString('Location Groups', $html);
        $this->assertStringNotContainsString('Column &#039;id&#039; in field list is ambiguous', $html);
    }

    public function test_plan_and_usage_page_renders(): void
    {
        $tenant = $this->createTenant();
        $user = $this->adminFor($tenant);
        $this->panelFor($tenant, $user);

        $response = $this->get(PlanAndUsage::getUrl([], true, 'dashboard', tenant: $tenant));

        $response->assertOk();
        $html = (string) $response->getContent();
        $this->assertStringContainsString('Plan &amp; Usage', $html);
        $this->assertStringContainsString('Current plan', $html);
        $this->assertStringNotContainsString('Exception', $html);
    }

    public function test_setup_go_live_summary_returns_tenant_members_without_ambiguous_id(): void
    {
        $tenant = $this->createTenant();
        $user = $this->adminFor($tenant);
        $this->adminFor($tenant);
        $this->panelFor($tenant, $user);

        $summary = (new SetupGoLive)->summary();

        $this->assertArrayHasKey('tenant_users', $summary);
        $this->assertCount(2, $summary['tenant_users']);
        $memberIds = array_map(fn (array $member): int => (int) $member['id'], $summary['tenant_users']);
        $this->assertContains((int) $user->id, $memberIds);
    }
}
