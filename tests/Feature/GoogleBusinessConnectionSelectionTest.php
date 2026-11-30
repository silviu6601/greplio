<?php

namespace Tests\Feature;

use App\Models\Location;
use App\Models\LocationOnboarding;
use App\Services\GoogleBusiness\BundleSocialException;
use App\Services\GoogleBusiness\GoogleBusinessConnectionService;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

class GoogleBusinessConnectionSelectionTest extends FeatureTest
{
    private function configureBundleSocial(): void
    {
        config()->set('services.bundle_social.enabled', true);
        config()->set('services.bundle_social.api_key', 'test-bundle-key');
        config()->set('services.bundle_social.base_url', 'https://bundle.test');
    }

    public function test_external_id_selects_the_exact_matching_channel_not_the_first_channel(): void
    {
        $this->configureBundleSocial();
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        $onboarding = LocationOnboarding::query()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'bundle_team_id' => 'team_selection',
            'status' => 'connecting',
        ]);

        Http::fake([
            'https://bundle.test/api/v1/social-account/by-type*' => Http::response([
                'id' => 'account_selection',
                'type' => 'GOOGLE_BUSINESS',
                'teamId' => 'team_selection',
                'externalId' => 'google_second',
                'channels' => [
                    ['id' => 'google_first', 'name' => 'First Business', 'address' => '1 First Road'],
                    ['id' => 'google_second', 'name' => 'Second Business', 'address' => '2 Second Road'],
                ],
            ]),
        ]);

        $selection = app(GoogleBusinessConnectionService::class)
            ->onboardingChannelSelection($onboarding);

        $this->assertSame('google_second', $selection['external_id']);
        $this->assertSame('google_second', $selection['selected_channel']['id']);
        $this->assertSame('Second Business', $selection['selected_channel']['name']);
    }

    public function test_missing_external_id_returns_selection_fallback_without_guessing(): void
    {
        $this->configureBundleSocial();
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        $onboarding = LocationOnboarding::query()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'bundle_team_id' => 'team_no_selection',
            'status' => 'connecting',
        ]);

        Http::fake([
            'https://bundle.test/api/v1/social-account/by-type*' => Http::response([
                'id' => 'account_no_selection',
                'type' => 'GOOGLE_BUSINESS',
                'teamId' => 'team_no_selection',
                'externalId' => null,
                'channels' => [
                    ['id' => 'google_first', 'name' => 'First Business', 'address' => null],
                    ['id' => 'google_second', 'name' => 'Second Business', 'address' => null],
                ],
            ]),
        ]);

        $selection = app(GoogleBusinessConnectionService::class)
            ->onboardingChannelSelection($onboarding);

        $this->assertNull($selection['selected_channel']);
        $this->assertCount(2, $selection['channels']);
    }

    public function test_account_team_mismatch_is_rejected(): void
    {
        $this->configureBundleSocial();
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        $onboarding = LocationOnboarding::query()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'bundle_team_id' => 'team_expected',
            'status' => 'connecting',
        ]);

        Http::fake([
            'https://bundle.test/api/v1/social-account/by-type*' => Http::response([
                'id' => 'account_wrong_team',
                'type' => 'GOOGLE_BUSINESS',
                'teamId' => 'team_different',
                'externalId' => 'google_one',
                'channels' => [['id' => 'google_one', 'name' => 'Business', 'address' => null]],
            ]),
        ]);

        $this->expectException(BundleSocialException::class);

        app(GoogleBusinessConnectionService::class)
            ->onboardingChannelSelection($onboarding);
    }

    public function test_provider_reconciliation_marks_a_mismatched_connected_location_as_needing_attention(): void
    {
        $this->configureBundleSocial();
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'bundle_team_id' => 'team_health_mismatch',
            'google_account_id' => 'account_health_mismatch',
            'google_location_id' => 'google_expected',
            'google_connection_status' => 'connected',
            'google_connected_at' => now(),
        ]);

        Http::fake([
            'https://bundle.test/api/v1/social-account/by-type*' => Http::response([
                'id' => 'account_health_mismatch',
                'type' => 'GOOGLE_BUSINESS',
                'teamId' => 'team_health_mismatch',
                'externalId' => 'google_different',
                'channels' => [
                    ['id' => 'google_expected', 'name' => 'Expected Business', 'address' => null],
                    ['id' => 'google_different', 'name' => 'Different Business', 'address' => null],
                ],
            ]),
        ]);

        app(GoogleBusinessConnectionService::class)->googleAccount($location);

        $location->refresh();
        $this->assertSame('error', $location->google_connection_status);
        $this->assertFalse($location->isGoogleConnected());
    }

    public function test_provider_reconciliation_clears_a_stale_connected_state_when_the_account_is_missing(): void
    {
        $this->configureBundleSocial();
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'bundle_team_id' => 'team_health_missing',
            'google_account_id' => 'account_health_missing',
            'google_location_id' => 'google_missing',
            'google_connection_status' => 'connected',
            'google_connected_at' => now(),
        ]);

        Http::fake([
            'https://bundle.test/api/v1/social-account/by-type*' => Http::response('', 404),
        ]);

        $this->assertNull(app(GoogleBusinessConnectionService::class)->googleAccount($location));

        $location->refresh();
        $this->assertNull($location->google_account_id);
        $this->assertSame('error', $location->google_connection_status);
        $this->assertFalse($location->isGoogleConnected());
    }

    public function test_reconnect_rejects_a_different_verified_business_identity(): void
    {
        $this->configureBundleSocial();
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'bundle_team_id' => 'team_identity',
            'google_location_id' => 'google_original',
            'google_connection_status' => 'not_connected',
        ]);

        Http::fake([
            'https://bundle.test/api/v1/social-account/by-type*' => Http::response([
                'id' => 'account_identity',
                'type' => 'GOOGLE_BUSINESS',
                'teamId' => 'team_identity',
                'externalId' => 'google_different',
                'channels' => [
                    ['id' => 'google_original', 'name' => 'Original', 'address' => null],
                    ['id' => 'google_different', 'name' => 'Different', 'address' => null],
                ],
            ]),
        ]);

        $this->expectException(ValidationException::class);

        app(GoogleBusinessConnectionService::class)
            ->locationChannelSelection($location);
    }

    public function test_manual_selection_is_not_saved_when_provider_verification_does_not_match(): void
    {
        $this->configureBundleSocial();
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'bundle_team_id' => 'team_manual_verify',
            'google_connection_status' => 'not_connected',
        ]);

        Http::fake([
            'https://bundle.test/api/v1/social-account/by-type*' => Http::response([
                'id' => 'account_manual_verify',
                'type' => 'GOOGLE_BUSINESS',
                'teamId' => 'team_manual_verify',
                'externalId' => null,
                'channels' => [
                    ['id' => 'google_selected', 'name' => 'Selected', 'address' => null],
                    ['id' => 'google_other', 'name' => 'Other', 'address' => null],
                ],
            ]),
            'https://bundle.test/api/v1/social-account/set-channel' => Http::response([
                'id' => 'account_manual_verify',
                'type' => 'GOOGLE_BUSINESS',
                'teamId' => 'team_manual_verify',
                'externalId' => 'google_other',
                'channels' => [
                    ['id' => 'google_selected', 'name' => 'Selected', 'address' => null],
                    ['id' => 'google_other', 'name' => 'Other', 'address' => null],
                ],
            ]),
        ]);

        try {
            app(GoogleBusinessConnectionService::class)
                ->connectLocation($location, 'google_selected');

            $this->fail('Expected provider verification to fail.');
        } catch (BundleSocialException) {
            $this->assertNull($location->refresh()->google_location_id);
            $this->assertSame('not_connected', $location->google_connection_status);
        }
    }

    public function test_disconnect_preserves_the_google_identity_for_safe_reconnect(): void
    {
        $this->configureBundleSocial();
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'bundle_team_id' => 'team_disconnect',
            'google_account_id' => 'account_disconnect',
            'google_location_id' => 'google_disconnect',
            'google_location_name' => 'Disconnect Business',
            'google_location_address' => '1 Disconnect Road',
            'google_connection_status' => 'connected',
            'google_connected_at' => now(),
        ]);

        Http::fake([
            'https://bundle.test/api/v1/social-account/disconnect' => Http::response(['id' => 'account_disconnect']),
        ]);

        app(GoogleBusinessConnectionService::class)->disconnect($location);

        $location->refresh();
        $this->assertSame('google_disconnect', $location->google_location_id);
        $this->assertSame('Disconnect Business', $location->google_location_name);
        $this->assertSame('not_connected', $location->google_connection_status);
        $this->assertNull($location->google_connected_at);
    }
}
