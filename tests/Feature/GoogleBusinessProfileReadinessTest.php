<?php

namespace Tests\Feature;

use App\Filament\Dashboard\Resources\ReviewReplyDrafts\Pages\ListReviewReplyDrafts;
use App\Filament\Dashboard\Resources\ReviewReplyDrafts\ReviewReplyDraftResource;
use App\Models\ExternalLocationIdentity;
use App\Models\Location;
use App\Models\Tenant;
use App\Services\Greplio\GoogleBusinessProfileReadinessService;
use App\Services\Greplio\ReviewReplyProviderCapabilityService;
use Illuminate\Support\Facades\Http;
use ReflectionClass;

class GoogleBusinessProfileReadinessTest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        $this->disableGoogleBusinessProfile();
    }

    public function test_doctor_command_reports_disabled_when_feature_flag_false(): void
    {
        $tenant = $this->createTenant();

        $this->artisan('greplio:doctor-google-business-profile', ['--tenant-id' => $tenant->id])
            ->expectsOutput('enabled: no')
            ->expectsOutput('can_connect: no')
            ->expectsOutput('can_publish: no')
            ->expectsOutput('status: disabled')
            ->expectsOutput('external_google_call_attempted: no')
            ->assertSuccessful();
    }

    public function test_missing_client_id_secret_and_redirect_uri_are_reported_safely(): void
    {
        config()->set('services.google_business_profile.enabled', true);
        config()->set('services.google_business_profile.scopes', GoogleBusinessProfileReadinessService::REQUIRED_SCOPE);
        $tenant = $this->createTenant();

        $this->artisan('greplio:doctor-google-business-profile', ['--tenant-id' => $tenant->id])
            ->expectsOutput('enabled: yes')
            ->expectsOutput('has_client_id: no')
            ->expectsOutput('has_client_secret: no')
            ->expectsOutput('redirect_uri_configured: no')
            ->expectsOutput('required_scope_present: yes')
            ->expectsOutput('status: missing_config')
            ->expectsOutput('missing_configuration: client_id, client_secret, redirect_uri')
            ->doesntExpectOutputToContain('super-secret')
            ->assertSuccessful();
    }

    public function test_client_secret_is_never_printed(): void
    {
        $this->enableGoogleBusinessProfile(clientSecret: 'super-secret-client-secret');
        $tenant = $this->createTenant();

        $this->artisan('greplio:doctor-google-business-profile', ['--tenant-id' => $tenant->id])
            ->expectsOutput('has_client_secret: yes')
            ->doesntExpectOutputToContain('super-secret-client-secret')
            ->assertSuccessful();
    }

    public function test_required_business_manage_scope_is_detected(): void
    {
        config()->set('services.google_business_profile.enabled', true);
        config()->set('services.google_business_profile.client_id', 'client-id');
        config()->set('services.google_business_profile.client_secret', 'secret');
        config()->set('services.google_business_profile.redirect_uri', 'https://greplio.test/google-business-profile/callback');
        config()->set('services.google_business_profile.scopes', 'openid email');
        $tenant = $this->createTenant();

        $readiness = app(GoogleBusinessProfileReadinessService::class)->readiness($tenant);

        $this->assertFalse($readiness['required_scope_present']);
        $this->assertContains('business_manage_scope', $readiness['missing_configuration']);

        config()->set('services.google_business_profile.scopes', GoogleBusinessProfileReadinessService::REQUIRED_SCOPE);

        $readiness = app(GoogleBusinessProfileReadinessService::class)->readiness($tenant);

        $this->assertTrue($readiness['required_scope_present']);
    }

    public function test_location_missing_google_identity_returns_needs_location_identity(): void
    {
        $this->enableGoogleBusinessProfile();
        [$tenant, $location] = $this->location();

        $readiness = app(GoogleBusinessProfileReadinessService::class)->readiness($tenant, $location);

        $this->assertSame('needs_location_identity', $readiness['status']);
        $this->assertFalse($readiness['can_publish']);
        $this->assertContains('google_identity', $readiness['missing_location_requirements']);
    }

    public function test_location_with_google_identity_but_no_connection_returns_needs_google_connection(): void
    {
        $this->enableGoogleBusinessProfile();
        [$tenant, $location] = $this->location();
        $this->googleIdentity($location);

        $readiness = app(GoogleBusinessProfileReadinessService::class)->readiness($tenant, $location);

        $this->assertSame('needs_google_connection', $readiness['status']);
        $this->assertTrue($readiness['has_google_identity']);
        $this->assertTrue($readiness['has_place_id_or_cid']);
        $this->assertFalse($readiness['has_google_connection']);
    }

    public function test_provider_capability_returns_false_until_oauth_connected(): void
    {
        $this->enableGoogleBusinessProfile();
        [, $location] = $this->location();
        $this->googleIdentity($location);

        $capability = app(ReviewReplyProviderCapabilityService::class)->capability('google', $location);

        $this->assertSame('google', $capability['provider']);
        $this->assertFalse($capability['can_publish']);
        $this->assertSame('needs_google_oauth_connection', $capability['reason']);
    }

    public function test_provider_capability_reports_verification_unknown_after_connection_placeholder(): void
    {
        $this->enableGoogleBusinessProfile();
        [, $location] = $this->location();
        $this->googleIdentity($location, [
            'google_business_profile_connected' => true,
        ]);

        $capability = app(ReviewReplyProviderCapabilityService::class)->capability('google', $location);

        $this->assertFalse($capability['can_publish']);
        $this->assertSame('verification_unknown', $capability['reason']);
    }

    public function test_dataforseo_remains_not_a_publishing_provider(): void
    {
        $capability = app(ReviewReplyProviderCapabilityService::class)->capability('dataforseo');

        $this->assertFalse($capability['can_publish']);
        $this->assertSame('not_a_reply_publishing_provider', $capability['reason']);
    }

    public function test_ui_does_not_expose_secrets(): void
    {
        $resourceSource = file_get_contents((new ReflectionClass(ReviewReplyDraftResource::class))->getFileName());
        $pageSource = file_get_contents((new ReflectionClass(ListReviewReplyDrafts::class))->getFileName());
        $source = $resourceSource.$pageSource;

        $this->assertStringContainsString('Google publishing not connected', $source);
        $this->assertStringContainsString('Publishing to Google is not enabled yet', $source);
        $this->assertStringNotContainsString('client_secret', strtolower($source));
        $this->assertStringNotContainsString('api_key', strtolower($source));
        $this->assertStringNotContainsString('access_token', strtolower($source));
        $this->assertStringNotContainsString('refresh_token', strtolower($source));
    }

    public function test_tenant_isolation_is_respected(): void
    {
        $this->enableGoogleBusinessProfile();
        [$tenant] = $this->location();
        [$otherTenant, $otherLocation] = $this->location();

        $this->artisan('greplio:doctor-google-business-profile', [
            '--tenant-id' => $tenant->id,
            '--location-id' => $otherLocation->id,
        ])
            ->expectsOutput('No location was found for the provided tenant and location id.')
            ->assertFailed();

        $this->expectException(\InvalidArgumentException::class);

        app(GoogleBusinessProfileReadinessService::class)->readiness($tenant, $otherLocation);
    }

    private function disableGoogleBusinessProfile(): void
    {
        config()->set('services.google_business_profile.enabled', false);
        config()->set('services.google_business_profile.client_id', null);
        config()->set('services.google_business_profile.client_secret', null);
        config()->set('services.google_business_profile.redirect_uri', null);
        config()->set('services.google_business_profile.scopes', GoogleBusinessProfileReadinessService::REQUIRED_SCOPE);
    }

    private function enableGoogleBusinessProfile(string $clientSecret = 'test-client-secret'): void
    {
        config()->set('services.google_business_profile.enabled', true);
        config()->set('services.google_business_profile.client_id', 'test-client-id');
        config()->set('services.google_business_profile.client_secret', $clientSecret);
        config()->set('services.google_business_profile.redirect_uri', 'https://greplio.test/google-business-profile/callback');
        config()->set('services.google_business_profile.scopes', GoogleBusinessProfileReadinessService::REQUIRED_SCOPE);
    }

    /**
     * @return array{0: Tenant, 1: Location}
     */
    private function location(): array
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
        ]);

        return [$tenant, $location];
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    private function googleIdentity(Location $location, array $metadata = []): ExternalLocationIdentity
    {
        return ExternalLocationIdentity::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'provider_slug' => 'google',
            'external_id_type' => 'place_id',
            'external_id_value' => 'ChIJ1234567890abcdef',
            'provider_location_id' => 'ChIJ1234567890abcdef',
            'place_id' => 'ChIJ1234567890abcdef',
            'cid' => '12345678901234567890',
            'metadata' => $metadata,
        ]);
    }
}
