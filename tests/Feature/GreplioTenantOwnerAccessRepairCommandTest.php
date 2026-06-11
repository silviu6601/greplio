<?php

namespace Tests\Feature;

use App\Constants\TenancyPermissionConstants;
use App\Models\Tenant;
use App\Models\User;
use App\Services\TenantCreationService;
use App\Services\TenantPermissionService;
use Illuminate\Support\Facades\Artisan;

class GreplioTenantOwnerAccessRepairCommandTest extends FeatureTest
{
    public function test_dry_run_reports_missing_owner_access_without_writing(): void
    {
        [$tenant, $owner] = $this->tenantOwnerWithoutRole();

        Artisan::call('greplio:repair-tenant-owner-access', [
            '--email' => $owner->email,
        ]);

        $payload = json_decode(Artisan::output(), true);

        $this->assertTrue($payload['dry_run']);
        $this->assertContains('assign_owner_role', $payload['plans'][0]['changes']);
        $this->assertSame([], app(TenantPermissionService::class)->getTenantUserRoles($tenant, $owner));
    }

    public function test_execute_assigns_missing_owner_role_and_permissions(): void
    {
        [$tenant, $owner] = $this->tenantOwnerWithoutRole();

        Artisan::call('greplio:repair-tenant-owner-access', [
            '--email' => $owner->email,
            '--execute' => true,
        ]);

        $service = app(TenantPermissionService::class);

        $this->assertContains(TenancyPermissionConstants::TENANT_CREATOR_ROLE, $service->getTenantUserRoles($tenant, $owner));
        $this->assertTrue($service->tenantUserHasPermissionTo($tenant, $owner, TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS));
        $this->assertTrue($service->tenantUserHasPermissionTo($tenant, $owner, TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS));
    }

    /**
     * @return array{0: Tenant, 1: User}
     */
    private function tenantOwnerWithoutRole(): array
    {
        $owner = $this->createUser(attributes: ['email' => 'owner-'.uniqid().'@example.com']);
        $tenant = app(TenantCreationService::class)->createTenant($owner);

        app(TenantPermissionService::class)->removeAllTenantUserRoles($tenant, $owner);

        return [$tenant, $owner];
    }
}
