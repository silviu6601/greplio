<?php

namespace Tests\Feature;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\ReviewReplyDrafts\Pages\ViewReviewReplyDraft;
use App\Filament\Dashboard\Resources\ReviewReplyDrafts\ReviewReplyDraftResource;
use App\Filament\Dashboard\Resources\ReviewRiskAlerts\Pages\ListReviewRiskAlerts;
use App\Filament\Dashboard\Resources\ReviewRiskAlerts\Pages\ViewReviewRiskAlert;
use App\Filament\Dashboard\Resources\ReviewRiskAlerts\ReviewRiskAlertResource;
use App\Filament\Dashboard\Resources\Reviews\Pages\ListReviews;
use App\Filament\Dashboard\Resources\Reviews\Pages\ViewReview;
use App\Filament\Dashboard\Resources\Reviews\ReviewResource;
use App\Models\Location;
use App\Models\LocationUserAssignment;
use App\Models\Review;
use App\Models\ReviewReplyDraft;
use App\Models\ReviewRiskAlert;
use App\Services\TenantPermissionService;
use Filament\Facades\Filament;
use Livewire\Livewire;

class GreplioRecordDetailPagesTest extends FeatureTest
{
    public function test_assigned_user_can_view_review_detail_for_assigned_location(): void
    {
        [$tenant, $location, $user] = $this->tenantLocationUser();
        $this->assignLocation($tenant, $location, $user);
        $review = Review::factory()->create([
            'location_id' => $location->id,
            'reviewer_name' => 'Safe Reviewer',
            'review_text' => 'Safe review text',
        ]);

        $this->actingAsDashboardUser($user, $tenant);

        Livewire::test(ViewReview::class, ['record' => $review->id])
            ->assertSee('Safe Reviewer')
            ->assertSee('Safe review text');

        $this->withExceptionHandling()
            ->get(ReviewResource::getUrl('view', ['record' => $review], true, 'dashboard', tenant: $tenant))
            ->assertOk();
    }

    public function test_assigned_user_cannot_view_review_detail_for_unassigned_location(): void
    {
        [$tenant, $location, $user] = $this->tenantLocationUser();
        $otherLocation = Location::factory()->create(['tenant_id' => $tenant->id]);
        $this->assignLocation($tenant, $location, $user);
        $review = Review::factory()->create(['location_id' => $otherLocation->id]);

        $this->actingAsDashboardUser($user, $tenant);

        $response = $this->withExceptionHandling()
            ->get(ReviewResource::getUrl('view', ['record' => $review], true, 'dashboard', tenant: $tenant));

        $this->assertContains($response->status(), [403, 404]);
    }

    public function test_admin_can_view_tenant_review_detail(): void
    {
        [$tenant, $location, $admin] = $this->tenantLocationUser();
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $admin, TenancyPermissionConstants::ROLE_ADMIN);
        $review = Review::factory()->create([
            'location_id' => $location->id,
            'reviewer_name' => 'Admin Visible Reviewer',
        ]);

        $this->actingAsDashboardUser($admin, $tenant);

        Livewire::test(ViewReview::class, ['record' => $review->id])
            ->assertSee('Admin Visible Reviewer');
    }

    public function test_cross_tenant_review_detail_is_blocked(): void
    {
        [$tenant, $location, $user] = $this->tenantLocationUser();
        [$foreignTenant, $foreignLocation] = $this->tenantLocation();
        $this->assignLocation($tenant, $location, $user);
        $review = Review::factory()->create(['location_id' => $foreignLocation->id]);

        $this->actingAsDashboardUser($user, $tenant);

        $response = $this->withExceptionHandling()
            ->get(ReviewResource::getUrl('view', ['record' => $review], true, 'dashboard', tenant: $tenant));

        $this->assertSame($foreignTenant->id, $review->tenant_id);
        $this->assertContains($response->status(), [403, 404]);
    }

    public function test_reply_draft_detail_respects_location_access(): void
    {
        [$tenant, $location, $user] = $this->tenantLocationUser();
        $otherLocation = Location::factory()->create(['tenant_id' => $tenant->id]);
        $this->assignLocation($tenant, $location, $user);
        $visibleReview = Review::factory()->create(['location_id' => $location->id, 'review_text' => 'Visible review']);
        $hiddenReview = Review::factory()->create(['location_id' => $otherLocation->id, 'review_text' => 'Hidden review']);
        $visibleDraft = ReviewReplyDraft::factory()->create(['review_id' => $visibleReview->id, 'draft_text' => 'Visible draft']);
        $hiddenDraft = ReviewReplyDraft::factory()->create(['review_id' => $hiddenReview->id, 'draft_text' => 'Hidden draft']);

        $this->actingAsDashboardUser($user, $tenant);

        Livewire::test(ViewReviewReplyDraft::class, ['record' => $visibleDraft->id])
            ->assertSee('Visible draft')
            ->assertSee('Visible review');

        $response = $this->withExceptionHandling()
            ->get(ReviewReplyDraftResource::getUrl('view', ['record' => $hiddenDraft], true, 'dashboard', tenant: $tenant));

        $this->assertContains($response->status(), [403, 404]);
    }

    public function test_risk_alert_detail_respects_location_access(): void
    {
        // Step 26B.1 — the legacy Risk Alerts pages are the rollback surface.
        config()->set('services.greplio.customer_issues.enabled', false);

        [$tenant, $location, $user] = $this->tenantLocationUser();
        $otherLocation = Location::factory()->create(['tenant_id' => $tenant->id]);
        $this->assignLocation($tenant, $location, $user);
        $visibleReview = Review::factory()->create(['location_id' => $location->id, 'review_text' => 'Visible risk review']);
        $hiddenReview = Review::factory()->create(['location_id' => $otherLocation->id]);
        $visibleAlert = ReviewRiskAlert::factory()->create(['review_id' => $visibleReview->id, 'summary' => 'Visible risk summary']);
        $hiddenAlert = ReviewRiskAlert::factory()->create(['review_id' => $hiddenReview->id, 'summary' => 'Hidden risk summary']);

        $this->actingAsDashboardUser($user, $tenant);

        /*
         * Step 26B.1 — the legacy detail page is the rollback surface. Its
         * infolist shows the review and the manager guidance rather than the raw
         * alert summary column that the redesigned surface dropped, so the
         * location-access test asserts on the review text it does render.
         */
        Livewire::test(ViewReviewRiskAlert::class, ['record' => $visibleAlert->id])
            ->assertSee('Visible risk review');

        $response = $this->withExceptionHandling()
            ->get(ReviewRiskAlertResource::getUrl('view', ['record' => $hiddenAlert], true, 'dashboard', tenant: $tenant));

        $this->assertContains($response->status(), [403, 404]);
    }

    public function test_table_view_actions_appear_only_for_authorized_records(): void
    {
        // Step 26B.1 — the legacy Risk Alerts table renders only on rollback.
        config()->set('services.greplio.customer_issues.enabled', false);

        [$tenant, $location, $user] = $this->tenantLocationUser();
        $otherLocation = Location::factory()->create(['tenant_id' => $tenant->id]);
        $this->assignLocation($tenant, $location, $user);
        $visibleReview = Review::factory()->create(['location_id' => $location->id, 'review_text' => 'Visible table review']);
        $hiddenReview = Review::factory()->create(['location_id' => $otherLocation->id, 'review_text' => 'Hidden table review']);
        $visibleAlert = ReviewRiskAlert::factory()->create(['review_id' => $visibleReview->id]);

        $this->actingAsDashboardUser($user, $tenant);

        Livewire::test(ListReviews::class)
            ->assertTableActionVisible('view', $visibleReview)
            ->assertTableActionHasUrl('view', ReviewResource::getUrl('view', ['record' => $visibleReview]), $visibleReview)
            ->mountTableAction('readAndReply', $visibleReview)
            ->assertMountedActionModalSee('Visible table review')
            ->assertSee('Visible table review')
            ->assertDontSee('Hidden table review');

        Livewire::test(ListReviewRiskAlerts::class)
            ->assertTableActionVisible('viewAlertDetails', $visibleAlert);

        $this->assertFalse(ReviewResource::getEloquentQuery()->whereKey($hiddenReview->id)->exists());
    }

    private function tenantLocationUser(): array
    {
        [$tenant, $location] = $this->tenantLocation();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
        ]);

        return [$tenant, $location, $user];
    }

    private function tenantLocation(): array
    {
        $tenant = $this->createTenant();

        return [$tenant, Location::factory()->create(['tenant_id' => $tenant->id])];
    }

    private function assignLocation($tenant, Location $location, $user): void
    {
        LocationUserAssignment::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'user_id' => $user->id,
        ]);
    }

    private function actingAsDashboardUser($user, $tenant): void
    {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);
    }
}
