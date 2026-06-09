<?php

namespace Tests\Feature;

use App\Constants\ReviewSyncStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\Reviews\ReviewResource;
use App\Filament\Dashboard\Resources\ReviewSyncRuns\ReviewSyncRunResource;
use App\Models\ExternalLocationIdentity;
use App\Models\Location;
use App\Models\Review;
use App\Models\ReviewSyncRun;
use App\Services\Greplio\ReviewProviders\Contracts\ReviewProviderInterface;
use App\Services\Greplio\ReviewProviders\FakeReviewProvider;
use App\Services\Greplio\ReviewSyncService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Gate;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;

class ReviewSyncFoundationTest extends FeatureTest
{
    public function test_review_belongs_to_tenant_and_location(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
        ]);

        $review = Review::factory()->create([
            'location_id' => $location->id,
        ]);

        $this->assertTrue($review->tenant->is($tenant));
        $this->assertTrue($review->location->is($location));
    }

    public function test_review_sync_run_belongs_to_tenant_and_location(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
        ]);

        $syncRun = ReviewSyncRun::factory()->create([
            'location_id' => $location->id,
        ]);

        $this->assertTrue($syncRun->tenant->is($tenant));
        $this->assertTrue($syncRun->location->is($location));
    }

    public function test_tenant_a_cannot_see_tenant_b_reviews(): void
    {
        [$tenantA, $tenantB, $user] = $this->createTenantIsolationFixture([
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
        ]);

        $tenantAReview = $this->createReviewForTenant($tenantA);
        $tenantBReview = $this->createReviewForTenant($tenantB);

        $this->assertTrue(Gate::forUser($user)->allows('view', $tenantAReview));
        $this->assertFalse(Gate::forUser($user)->allows('view', $tenantBReview));
    }

    public function test_tenant_a_cannot_edit_tenant_b_reviews(): void
    {
        [$tenantA, $tenantB, $user] = $this->createTenantIsolationFixture([
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEWS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
        ]);

        $tenantAReview = $this->createReviewForTenant($tenantA);
        $tenantBReview = $this->createReviewForTenant($tenantB);

        $this->assertTrue(Gate::forUser($user)->allows('update', $tenantAReview));
        $this->assertFalse(Gate::forUser($user)->allows('update', $tenantBReview));
    }

    public function test_tenant_a_cannot_delete_tenant_b_reviews(): void
    {
        [$tenantA, $tenantB, $user] = $this->createTenantIsolationFixture([
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEWS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
        ]);

        $tenantAReview = $this->createReviewForTenant($tenantA);
        $tenantBReview = $this->createReviewForTenant($tenantB);

        $this->assertTrue(Gate::forUser($user)->allows('delete', $tenantAReview));
        $this->assertFalse(Gate::forUser($user)->allows('delete', $tenantBReview));
    }

    public function test_tenant_a_cannot_see_tenant_b_review_sync_runs(): void
    {
        [$tenantA, $tenantB, $user] = $this->createTenantIsolationFixture([
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_SYNCS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
        ]);

        $tenantASyncRun = $this->createReviewSyncRunForTenant($tenantA);
        $tenantBSyncRun = $this->createReviewSyncRunForTenant($tenantB);

        $this->assertTrue(Gate::forUser($user)->allows('view', $tenantASyncRun));
        $this->assertFalse(Gate::forUser($user)->allows('view', $tenantBSyncRun));
    }

    public function test_review_resource_query_is_tenant_scoped(): void
    {
        [$tenantA, $tenantB, $user] = $this->createTenantIsolationFixture([
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
        ]);

        $tenantAReview = $this->createReviewForTenant($tenantA);
        $tenantBReview = $this->createReviewForTenant($tenantB);

        $this->actingAs($user);
        $this->setDashboardTenant($tenantA);

        $reviewIds = ReviewResource::getEloquentQuery()->pluck('id');

        $this->assertTrue($reviewIds->contains($tenantAReview->id));
        $this->assertFalse($reviewIds->contains($tenantBReview->id));
    }

    public function test_review_sync_run_resource_query_is_tenant_scoped(): void
    {
        [$tenantA, $tenantB, $user] = $this->createTenantIsolationFixture([
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_SYNCS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
        ]);

        $tenantASyncRun = $this->createReviewSyncRunForTenant($tenantA);
        $tenantBSyncRun = $this->createReviewSyncRunForTenant($tenantB);

        $this->actingAs($user);
        $this->setDashboardTenant($tenantA);

        $syncRunIds = ReviewSyncRunResource::getEloquentQuery()->pluck('id');

        $this->assertTrue($syncRunIds->contains($tenantASyncRun->id));
        $this->assertFalse($syncRunIds->contains($tenantBSyncRun->id));
    }

    public function test_review_permissions_are_enforced(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);

        $this->actingAs($user);
        $this->expectException(HttpException::class);

        $this->get(ReviewResource::getUrl('index', [], true, 'dashboard', tenant: $tenant));
    }

    public function test_review_resource_access_is_allowed_with_view_review_permission(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
        ]);

        $this->actingAs($user);

        $this->get(ReviewResource::getUrl('index', [], true, 'dashboard', tenant: $tenant))
            ->assertSuccessful();
    }

    public function test_review_sync_run_permissions_are_enforced(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);

        $this->actingAs($user);
        $this->expectException(HttpException::class);

        $this->get(ReviewSyncRunResource::getUrl('index', [], true, 'dashboard', tenant: $tenant));
    }

    public function test_fake_review_provider_returns_normalized_review_data(): void
    {
        $location = Location::factory()->create();
        $identity = ExternalLocationIdentity::factory()->create([
            'location_id' => $location->id,
        ]);
        $provider = new FakeReviewProvider;

        $reviews = $provider->fetchReviews($location, $identity);

        $this->assertSame('fake', $provider->providerSlug());
        $this->assertFalse($provider->supportsReplyPublishing());
        $this->assertNotEmpty($reviews);
        $this->assertArrayHasKey('external_review_id', $reviews[0]);
        $this->assertArrayHasKey('rating', $reviews[0]);
        $this->assertArrayHasKey('review_text', $reviews[0]);
        $this->assertArrayHasKey('reviewed_at', $reviews[0]);
    }

    public function test_review_sync_service_creates_sync_run_and_upserts_reviews_without_crossing_tenants(): void
    {
        $tenantA = $this->createTenant();
        $tenantB = $this->createTenant();
        $locationA = Location::factory()->create([
            'tenant_id' => $tenantA->id,
        ]);
        $locationB = Location::factory()->create([
            'tenant_id' => $tenantB->id,
        ]);
        $identityA = ExternalLocationIdentity::factory()->create([
            'location_id' => $locationA->id,
        ]);
        $provider = new FakeReviewProvider;
        $service = app(ReviewSyncService::class);

        $syncRun = $service->sync($locationA, $provider, $identityA, [
            'depth' => 25,
        ]);
        $secondSyncRun = $service->sync($locationA, $provider, $identityA, [
            'depth' => 25,
        ]);

        $this->assertTrue($syncRun->tenant->is($tenantA));
        $this->assertTrue($syncRun->location->is($locationA));
        $this->assertSame(ReviewSyncStatus::COMPLETED, $syncRun->status);
        $this->assertSame(2, $syncRun->reviews_found);
        $this->assertSame(2, $syncRun->new_reviews_count);
        $this->assertSame(0, $syncRun->updated_reviews_count);
        $this->assertSame(0, Review::query()->where('tenant_id', $tenantB->id)->where('location_id', $locationB->id)->count());

        $this->assertSame(2, $secondSyncRun->reviews_found);
        $this->assertSame(0, $secondSyncRun->new_reviews_count);
        $this->assertSame(2, $secondSyncRun->updated_reviews_count);
        $this->assertSame(2, Review::query()->where('tenant_id', $tenantA->id)->where('location_id', $locationA->id)->count());
    }

    public function test_failed_review_sync_error_message_redacts_configured_secrets(): void
    {
        Config::set('services.dataforseo.password', 'super-secret-password');

        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
        ]);
        $provider = new class implements ReviewProviderInterface
        {
            public function providerSlug(): string
            {
                return 'secret-failing-provider';
            }

            public function supportsReplyPublishing(): bool
            {
                return false;
            }

            public function fetchReviews(Location $location, $identity = null, array $options = []): array
            {
                throw new RuntimeException('Provider failed with password super-secret-password.');
            }
        };

        try {
            app(ReviewSyncService::class)->sync($location, $provider);
        } catch (RuntimeException) {
            //
        }

        $syncRun = ReviewSyncRun::query()
            ->where('tenant_id', $tenant->id)
            ->where('provider_slug', 'secret-failing-provider')
            ->first();

        $this->assertNotNull($syncRun);
        $this->assertSame(ReviewSyncStatus::FAILED, $syncRun->status);
        $this->assertStringContainsString('[redacted]', $syncRun->error_message);
        $this->assertStringNotContainsString('super-secret-password', $syncRun->error_message);
    }

    private function createReviewForTenant($tenant): Review
    {
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
        ]);

        return Review::factory()->create([
            'location_id' => $location->id,
        ]);
    }

    private function createReviewSyncRunForTenant($tenant): ReviewSyncRun
    {
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
        ]);

        return ReviewSyncRun::factory()->create([
            'location_id' => $location->id,
        ]);
    }

    private function createTenantIsolationFixture(array $tenantPermissions): array
    {
        $tenantA = $this->createTenant();
        $tenantB = $this->createTenant();
        $user = $this->createUser($tenantA, $tenantPermissions);

        return [$tenantA, $tenantB, $user];
    }

    private function setDashboardTenant($tenant): void
    {
        Filament::setCurrentPanel(
            Filament::getPanel('dashboard'),
        );

        Filament::setTenant($tenant);
    }
}
