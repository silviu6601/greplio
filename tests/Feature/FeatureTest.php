<?php

namespace Tests\Feature;

use App\Constants\GreplioGoLiveState;
use App\Constants\LocationSocialDestinationStatus;
use App\Constants\SocialConnectionStatus;
use App\Constants\SocialPlatform;
use App\Constants\SocialWorkspaceRole;
use App\Constants\SocialWorkspaceStatus;
use App\Models\Location;
use App\Models\LocationSocialDestination;
use App\Models\SocialConnection;
use App\Models\SocialDestination;
use App\Models\SocialWorkspace;
use App\Models\Tenant;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Database\Seeders\Testing\TestingDatabaseSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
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

        $this->withoutExceptionHandling();
        $this->withoutVite();
        // Pixel verification performs real OpenAI vision calls; deterministic
        // feature tests disable it unless a focused test explicitly enables it.
        config()->set('services.greplio.google_post_pixel_verification_enabled', false);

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

        return $user;
    }

    protected function configureDefaultCurrency(): void
    {
        config()->set('app.default_currency', 'USD');
    }

    /**
     * Step 24A test helper — mark a tenant as live so the executive dashboard
     * (rather than the activation experience) renders.
     */
    protected function markTenantLive(Tenant $tenant, ?string $wentLiveAt = null): Tenant
    {
        $tenant->update([
            'go_live_state' => GreplioGoLiveState::LIVE,
            'go_live_at' => $wentLiveAt ?? now()->subDays(40)->toDateTimeString(),
            'activation_completed_at' => now()->subDays(45)->toDateTimeString(),
        ]);

        return $tenant->refresh();
    }

    /**
     * Step 24A test helper — give a location a verified primary Google
     * Business destination so canonical connection health reports connected.
     */
    protected function connectVerifiedGoogleDestination(Location $location): void
    {
        $workspace = SocialWorkspace::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'role' => SocialWorkspaceRole::PRIMARY,
            'status' => SocialWorkspaceStatus::ACTIVE,
        ]);
        $channelId = 'channel_'.Str::uuid();
        $connection = SocialConnection::factory()->create([
            'tenant_id' => $location->tenant_id,
            'social_workspace_id' => $workspace->id,
            'provider' => SocialPlatform::GOOGLE_BUSINESS,
            'status' => SocialConnectionStatus::CONNECTED,
            'selected_channel_id' => $channelId,
        ]);
        $destination = SocialDestination::factory()->create([
            'tenant_id' => $location->tenant_id,
            'social_connection_id' => $connection->id,
            'provider' => SocialPlatform::GOOGLE_BUSINESS,
            'external_channel_id' => $channelId,
        ]);
        LocationSocialDestination::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'social_workspace_id' => $workspace->id,
            'social_connection_id' => $connection->id,
            'social_destination_id' => $destination->id,
            'provider' => SocialPlatform::GOOGLE_BUSINESS,
            'provider_channel_id' => $channelId,
            'role' => SocialWorkspaceRole::PRIMARY,
            'status' => LocationSocialDestinationStatus::VERIFIED,
            'verified_at' => now(),
        ]);
    }
}
