<?php

namespace Tests\Feature;

use App\Constants\GreplioGoLiveState;
use App\Constants\LocationSocialDestinationStatus;
use App\Constants\LocationStatus;
use App\Constants\SocialConnectionStatus;
use App\Constants\SocialPlatform;
use App\Constants\SocialWorkspaceRole;
use App\Constants\SocialWorkspaceStatus;
use App\Models\ExternalLocationIdentity;
use App\Models\Location;
use App\Models\LocationSocialDestination;
use App\Models\Review;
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
        /*
         * Creating a Location or a Google ExternalLocationIdentity can trigger
         * the automatic initial setup sync, which dispatches real DataForSEO
         * jobs. Tests must never call an external provider, so the automatic
         * dispatch is off by default here (the same switch that several
         * focused tests already set by hand). Tests that explicitly verify the
         * automatic dispatch can switch it back on.
         */
        config()->set('greplio.auto_setup_sync_enabled', false);

        if (! static::$setUpHasRunOnce) {
            $this->artisan('migrate:fresh');
            $this->seedBaseData();

            static::$setUpHasRunOnce = true;
        } elseif (! $this->baseSeedDataIsPresent()) {
            /*
             * A RefreshDatabase-based test class can migrate the shared test
             * database mid-suite. Because the base seed only ran once per
             * process, every later class then failed with missing tenant roles
             * and missing base fixtures. Restore the base data so the suite is
             * independent of class execution order.
             */
            $this->seedBaseData();
        }

        $this->configureDefaultCurrency();
    }

    /**
     * Seed the base data every feature test relies on.
     */
    protected function seedBaseData(): void
    {
        $this->seed(TestingDatabaseSeeder::class);
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    /**
     * Cheap, scope-free check that the base seed data survived.
     */
    protected function baseSeedDataIsPresent(): bool
    {
        return DB::table('roles')->where('is_tenant_role', true)->exists();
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

        /*
         * Mirror App\Console\Commands\CreateAdminUser and the demo seeder: the
         * Filament admin panel pages/resources authorize on the Spatie "admin"
         * role (e.g. GeneralSettings requires the "update settings" permission),
         * so is_admin alone is not enough.
         */
        if (! $user->hasRole('admin')) {
            $user->assignRole('admin');
        }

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
     * Step 45B helper — put a tenant into the current ACTIVE activation state
     * so the mature manager briefing renders instead of the activation card.
     *
     * The activation state is derived from persisted truth: a monitored
     * location with first-value evidence plus the completed marker.
     */
    protected function activateTenantForDashboard(Tenant $tenant, ?Location $location = null): Location
    {
        $location ??= Location::factory()->create([
            'tenant_id' => $tenant->id,
            'status' => LocationStatus::ACTIVE,
        ]);

        if (! $location->externalLocationIdentities()->exists()) {
            ExternalLocationIdentity::factory()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $location->id,
                'provider_slug' => 'google',
            ]);
        }

        if (! Review::query()->where('tenant_id', $tenant->id)->where('location_id', $location->id)->exists()) {
            Review::factory()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $location->id,
            ]);
        }

        $this->markTenantLive($tenant);

        return $location;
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
