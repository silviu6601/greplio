<?php

namespace Tests\Feature;

use App\Models\ProviderPurchase;
use App\Models\Tenant;
use App\Models\User;
use App\Services\TenantPermissionService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Database\Seeders\Testing\TestingDatabaseSeeder;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class FeatureTest extends TestCase
{
    protected static bool $setUpHasRunOnce = false;

    protected function setUp(): void
    {
        parent::setUp();

        $dbName = DB::connection()->getDatabaseName();

        if (empty($dbName)) {
            throw new \RuntimeException('Refusing to run tests: no database name configured.');
        }

        if ($dbName === 'greplio') {
            throw new \RuntimeException("Refusing to run tests on non-testing database: {$dbName}");
        }

        if (! str_contains($dbName, 'test')) {
            throw new \RuntimeException("Refusing to run tests on non-testing database: {$dbName}");
        }

        // Bought answers are reused across requests, so none may carry over between tests.
        if (static::$setUpHasRunOnce) {
            ProviderPurchase::query()->delete();
        }

        $this->withoutExceptionHandling();
        $this->withoutVite();

        if (! static::$setUpHasRunOnce) {
            $this->artisan('migrate:fresh');
            $this->seed(TestingDatabaseSeeder::class);
            $this->seed(RolesAndPermissionsSeeder::class);

            static::$setUpHasRunOnce = true;
        }

        $this->configureDefaultCurrency();
    }

    protected function createUser(?Tenant $tenant = null, array $tenantPermissions = [], array $attributes = [])
    {
        $user = User::factory()->create($attributes);

        if ($tenant !== null) {
            $tenant->users()->attach($user);

            foreach ($tenantPermissions as $permission) {
                $user->tenants()->where('tenant_id', $tenant->id)->first()->pivot->givePermissionTo($permission);
            }
        }

        return $user;
    }

    protected function createTenant()
    {
        return Tenant::factory()->create();
    }

    protected function createAdminUser()
    {
        $user = User::factory()->create([
            'is_admin' => true,
        ]);
        $user->assignRole('admin');

        return $user;
    }

    /** The designated owner of the AI routing policy. */
    protected function createAiOwner()
    {
        $user = $this->createAdminUser();
        config(['services.ai_brain.owner_email' => $user->email]);

        return $user;
    }

    protected function giveTenantRole(Tenant $tenant, User $user, string $role): void
    {
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $user, $role);
    }

    protected function configureDefaultCurrency(): void
    {
        config()->set('app.default_currency', 'USD');
    }
}
