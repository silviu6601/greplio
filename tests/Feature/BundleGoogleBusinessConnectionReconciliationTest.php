<?php

namespace Tests\Feature;

use App\Constants\LocationConnectionState;
use App\Constants\SocialProvider;
use App\Constants\SocialWorkspaceRole;
use App\Constants\SocialWorkspaceStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\Reviews\Pages\ListReviews;
use App\Models\ExternalLocationIdentity;
use App\Models\Location;
use App\Models\LocationSocialDestination;
use App\Models\Review;
use App\Models\ReviewReplyDraft;
use App\Models\SocialConnection;
use App\Models\SocialWorkspace;
use App\Services\Greplio\BundleSocial\BundleGoogleBusinessConnectionService;
use App\Services\Greplio\BundleSocial\BundleSocialClientInterface;
use App\Services\Greplio\BundleSocial\HttpBundleSocialClient;
use App\Services\Greplio\LocationConnectionHealthService;
use Filament\Facades\Filament;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

class BundleGoogleBusinessConnectionReconciliationTest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('greplio.auto_setup_sync_enabled', false);
        config()->set('services.bundle_social.enabled', true);
        config()->set('services.bundle_social.base_url', 'https://api.bundle.social.test');
        config()->set('services.bundle_social.api_key', 'super-secret-test-key');
        config()->set('services.bundle_social.client_mode', 'http');
        $this->app->instance(BundleSocialClientInterface::class, new HttpBundleSocialClient);
    }

    public function test_reconcile_creates_verified_mapping_and_marks_google_ready(): void
    {
        $context = $this->reconciliationContext();
        $this->fakeConnectedTeam($context['team_id'], $context['account_id'], $context['channel_id'], 'Dental Clinic Demo Postify');

        $connection = app(BundleGoogleBusinessConnectionService::class)->reconcile($context['location']);

        $this->assertTrue($connection['connected']);
        $this->assertSame($context['team_id'], $connection['team_id']);
        $this->assertSame($context['account_id'], $connection['account_id']);
        $this->assertSame($context['channel_id'], $connection['channel_id']);

        $this->assertDatabaseHas('social_connections', [
            'social_workspace_id' => $context['workspace']->id,
            'external_social_account_id' => $context['account_id'],
            'selected_channel_id' => $context['channel_id'],
            'status' => 'connected',
        ]);
        $this->assertDatabaseHas('location_social_destinations', [
            'location_id' => $context['location']->id,
            'provider_channel_id' => $context['channel_id'],
            'status' => 'verified',
        ]);

        $health = app(LocationConnectionHealthService::class)->forLocation($context['location']);
        $this->assertSame(LocationConnectionState::CONNECTED, $health['state']);
        $this->assertTrue($health['posting_ready']);
        $this->assertTrue($health['review_reply_ready']);

        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'googleapis.com')
            || str_contains($request->url(), 'mybusiness'));
    }

    public function test_reconcile_does_not_use_wrong_or_empty_bundle_team(): void
    {
        $context = $this->reconciliationContext();
        Http::preventStrayRequests();
        Http::fake([
            'https://api.bundle.social.test/api/v1/team/'.$context['team_id'] => Http::response([
                'id' => $context['team_id'],
                'name' => 'Empty Team',
                'socialAccounts' => [],
            ]),
        ]);

        $connection = app(BundleGoogleBusinessConnectionService::class)->reconcile($context['location']);

        $this->assertFalse($connection['connected']);
        $this->assertSame(0, SocialConnection::query()
            ->where('social_workspace_id', $context['workspace']->id)
            ->count());
        $this->assertSame(0, LocationSocialDestination::query()
            ->where('location_id', $context['location']->id)
            ->count());
    }

    public function test_reconcile_does_not_create_binding_when_destination_is_ambiguous(): void
    {
        $context = $this->reconciliationContext();
        Http::preventStrayRequests();
        Http::fake([
            'https://api.bundle.social.test/api/v1/team/'.$context['team_id'] => Http::response([
                'id' => $context['team_id'],
                'name' => 'Ambiguous Team',
                'socialAccounts' => [
                    [
                        'id' => $context['account_id'],
                        'type' => 'GOOGLE_BUSINESS',
                        'displayName' => 'Dental Clinic Demo Postify',
                        'channels' => [
                            [
                                'id' => 'accounts/1/locations/2',
                                'name' => 'Dental Clinic Demo Postify',
                                'address' => 'First',
                            ],
                            [
                                'id' => 'accounts/1/locations/3',
                                'name' => 'Dental Clinic Demo Postify',
                                'address' => 'Second',
                            ],
                        ],
                    ],
                ],
            ]),
        ]);

        $connection = app(BundleGoogleBusinessConnectionService::class)->reconcile($context['location']);

        $this->assertFalse($connection['connected']);
        $this->assertNotNull($connection['reason']);
        $this->assertSame(0, LocationSocialDestination::query()
            ->where('location_id', $context['location']->id)
            ->count());
    }

    public function test_reviews_page_shows_post_action_after_reconciliation(): void
    {
        $context = $this->reconciliationContext(withReview: true);
        $this->fakeConnectedTeam($context['team_id'], $context['account_id'], $context['channel_id'], 'Dental Clinic Demo Postify');

        app(BundleGoogleBusinessConnectionService::class)->reconcile($context['location']);

        $this->actingAs($context['user']);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($context['tenant']);

        Livewire::test(ListReviews::class)
            ->assertTableActionVisible('postReplyToGoogle', $context['review'])
            ->assertTableActionHidden('connectGoogleBusiness', $context['review']);
    }

    /**
     * @return array<string, mixed>
     */
    private function reconciliationContext(bool $withReview = false): array
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEWS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
        ]);
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Dental Clinic Demo Postify',
            'google_maps_url' => 'https://maps.google.com/?cid=9132139443784924161',
        ]);
        ExternalLocationIdentity::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'provider_slug' => 'google',
            'provider_location_id' => 'ChIJfx_KMpz7ykARATwionDgu34',
            'place_id' => 'ChIJfx_KMpz7ykARATwionDgu34',
            'cid' => '9132139443784924161',
            'last_verified_at' => now(),
        ]);
        $teamId = 'team_'.fake()->unique()->uuid();
        $accountId = 'sa_'.fake()->unique()->uuid();
        $channelId = 'accounts/113955601912219533478/locations/'.(5000000 + $location->id);
        $workspace = SocialWorkspace::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'provider_slug' => SocialProvider::BUNDLE_SOCIAL,
            'external_team_id' => $teamId,
            'role' => SocialWorkspaceRole::PRIMARY,
            'status' => SocialWorkspaceStatus::ACTIVE,
            'name' => 'Greplio - Dental Clinic Demo Postify',
        ]);

        $review = null;
        if ($withReview) {
            $review = Review::factory()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $location->id,
                'rating' => 5,
            ]);
            ReviewReplyDraft::factory()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $location->id,
                'review_id' => $review->id,
                'draft_text' => 'Thank you for your kind review.',
            ]);
        }

        return [
            'tenant' => $tenant,
            'user' => $user,
            'location' => $location,
            'workspace' => $workspace,
            'team_id' => $teamId,
            'account_id' => $accountId,
            'channel_id' => $channelId,
            'review' => $review,
        ];
    }

    private function fakeConnectedTeam(string $teamId, string $accountId, string $channelId, string $name): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://api.bundle.social.test/api/v1/team/'.$teamId => Http::response([
                'id' => $teamId,
                'name' => 'Greplio - Dental Clinic Demo Postify',
                'socialAccounts' => [
                    [
                        'id' => $accountId,
                        'type' => 'GOOGLE_BUSINESS',
                        'displayName' => $name,
                        'externalId' => $channelId,
                        'channels' => [
                            [
                                'id' => $channelId,
                                'name' => $name,
                                'address' => 'neculau nr 2, iasi 700522, RO',
                            ],
                        ],
                    ],
                ],
            ]),
        ]);
    }
}
