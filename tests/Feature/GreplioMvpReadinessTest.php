<?php

namespace Tests\Feature;

use App\Constants\AlertNotificationChannel;
use App\Constants\AlertNotificationDeliveryStatus;
use App\Constants\GreplioAlertType;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\Dashboard;
use App\Filament\Dashboard\Pages\Overview;
use App\Filament\Dashboard\Resources\ReviewRequestSendingSettings\ReviewRequestSendingSettingResource;
use App\Models\AlertNotificationDelivery;
use App\Models\GreplioAlert;
use App\Models\Location;
use App\Models\Review;
use App\Models\ReviewRequestSendingSetting;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\Notifications\GreplioNotificationRelatedRecordResolver;
use App\Services\Greplio\Onboarding\GreplioOnboardingChecklistService;
use App\Services\TenantPermissionService;
use Filament\Facades\Filament;
use Illuminate\Session\Middleware\AuthenticateSession;

class GreplioMvpReadinessTest extends FeatureTest
{
    public function test_onboarding_action_links_are_urls_or_hidden_safely(): void
    {
        $tenant = $this->createTenant();
        $admin = $this->admin($tenant);
        $restricted = $this->createUser($tenant);

        $adminItems = app(GreplioOnboardingChecklistService::class)->checklistForTenant($tenant, $admin);
        $restrictedItems = app(GreplioOnboardingChecklistService::class)->checklistForTenant($tenant, $restricted);

        $this->assertNotEmpty(collect($adminItems)->pluck('action_url')->filter()->all());
        collect($adminItems)->pluck('action_url')->filter()->each(function (string $url): void {
            $this->assertStringStartsWith('http', $url);
            $this->assertStringNotContainsString('api_key', strtolower($url));
            $this->assertStringNotContainsString('webhook', strtolower(parse_url($url, PHP_URL_QUERY) ?? ''));
        });
        $this->assertSame([], collect($restrictedItems)->pluck('action_url')->filter()->values()->all());
    }

    public function test_notification_related_record_links_resolve_or_hide_safely(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $admin = $this->admin($tenant);
        $review = Review::factory()->create(['location_id' => $location->id]);
        $delivery = $this->delivery($tenant, $location, $review->id);
        $resolver = app(GreplioNotificationRelatedRecordResolver::class);

        $this->assertNotNull($resolver->urlFor($admin, $tenant, $resolver->resolve($delivery)));

        $otherTenant = $this->createTenant();
        $this->assertNull($resolver->urlFor($admin, $otherTenant, $resolver->resolve($delivery)));
    }

    public function test_sending_settings_page_does_not_expose_saved_secrets(): void
    {
        $tenant = $this->createTenant();
        $admin = $this->admin($tenant);
        $setting = ReviewRequestSendingSetting::factory()->create([
            'tenant_id' => $tenant->id,
            'smtp_password_encrypted' => 'smtp-secret-value',
            'twilio_auth_token_encrypted' => 'twilio-secret-value',
            'slack_webhook_url_encrypted' => 'https://hooks.slack.com/services/secret/path',
            'teams_webhook_url_encrypted' => 'https://outlook.office.com/webhook/secret/path',
        ]);

        $this->actingAsDashboardUser($admin, $tenant);

        $this->get(ReviewRequestSendingSettingResource::getUrl('edit', ['record' => $setting], true, 'dashboard', tenant: $tenant))
            ->assertSuccessful()
            ->assertSee('Configured')
            ->assertDontSee('smtp-secret-value')
            ->assertDontSee('twilio-secret-value')
            ->assertDontSee('https://hooks.slack.com/services/secret/path')
            ->assertDontSee('https://outlook.office.com/webhook/secret/path');
    }

    public function test_dashboard_widgets_render_for_admin_and_restricted_user(): void
    {
        $this->withoutMiddleware(AuthenticateSession::class);

        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $admin = $this->admin($tenant);
        $manager = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
        ]);
        $location->userAssignments()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $manager->id,
        ]);

        foreach ([$admin, $manager] as $user) {
            $this->actingAsDashboardUser($user, $tenant);
            // Overview is retired (its route redirects); the dashboard must
            // render for both the admin and the location-scoped manager.
            $this->get(Dashboard::getUrl(tenant: $tenant))->assertSuccessful();
        }
    }

    private function delivery(Tenant $tenant, Location $location, int $reviewId): AlertNotificationDelivery
    {
        $alert = GreplioAlert::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $reviewId,
            'alert_type' => GreplioAlertType::RISKY_REVIEW_DETECTED,
            'title' => 'Review needs attention',
            'metadata' => [
                'related_type' => 'review',
                'related_id' => $reviewId,
            ],
        ]);

        return AlertNotificationDelivery::factory()->create([
            'tenant_id' => $tenant->id,
            'greplio_alert_id' => $alert->id,
            'channel' => AlertNotificationChannel::IN_APP,
            'status' => AlertNotificationDeliveryStatus::SENT,
        ]);
    }

    private function admin(Tenant $tenant): User
    {
        $admin = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_CREATE_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_MANAGE_LOCATION_IDENTITIES,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEWS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_SYNCS,
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEW_REQUESTS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_REQUESTS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_REQUEST_SETTINGS,
            TenancyPermissionConstants::PERMISSION_INVITE_MEMBERS,
            TenancyPermissionConstants::PERMISSION_MANAGE_LOCATION_ASSIGNMENTS,
        ]);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $admin, TenancyPermissionConstants::ROLE_ADMIN);

        return $admin;
    }

    private function actingAsDashboardUser(User $user, Tenant $tenant): void
    {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);
    }
}
