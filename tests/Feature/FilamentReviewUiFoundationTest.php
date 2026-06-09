<?php

namespace Tests\Feature;

use App\Constants\ReviewReplyDraftStatus;
use App\Constants\ReviewRiskAlertStatus;
use App\Constants\ReviewRiskCategory;
use App\Constants\ReviewRiskSeverity;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\ReviewReplyDrafts\Pages\ListReviewReplyDrafts;
use App\Filament\Dashboard\Resources\ReviewReplyDrafts\ReviewReplyDraftResource;
use App\Filament\Dashboard\Resources\ReviewRiskAlerts\ReviewRiskAlertResource;
use App\Filament\Dashboard\Resources\Reviews\ReviewResource;
use App\Models\Location;
use App\Models\Review;
use App\Models\ReviewReplyDraft;
use App\Models\ReviewRiskAlert;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

class FilamentReviewUiFoundationTest extends FeatureTest
{
    public function test_review_resource_query_is_tenant_scoped_for_ui(): void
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

    public function test_risk_alert_resource_query_is_tenant_scoped(): void
    {
        [$tenantA, $tenantB, $user] = $this->createTenantIsolationFixture([
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
        ]);

        $tenantAAlert = $this->createRiskAlertForTenant($tenantA);
        $tenantBAlert = $this->createRiskAlertForTenant($tenantB);

        $this->actingAs($user);
        $this->setDashboardTenant($tenantA);

        $alertIds = ReviewRiskAlertResource::getEloquentQuery()->pluck('id');

        $this->assertTrue($alertIds->contains($tenantAAlert->id));
        $this->assertFalse($alertIds->contains($tenantBAlert->id));
    }

    public function test_reply_draft_resource_query_is_tenant_scoped(): void
    {
        [$tenantA, $tenantB, $user] = $this->createTenantIsolationFixture([
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
        ]);

        $tenantADraft = $this->createReplyDraftForTenant($tenantA);
        $tenantBDraft = $this->createReplyDraftForTenant($tenantB);

        $this->actingAs($user);
        $this->setDashboardTenant($tenantA);

        $draftIds = ReviewReplyDraftResource::getEloquentQuery()->pluck('id');

        $this->assertTrue($draftIds->contains($tenantADraft->id));
        $this->assertFalse($draftIds->contains($tenantBDraft->id));
    }

    public function test_reply_draft_resource_actions_update_statuses_without_publishing(): void
    {
        Http::fake();

        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEWS,
        ]);
        $draft = $this->createReplyDraftForTenant($tenant);

        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        Livewire::test(ListReviewReplyDrafts::class)
            ->callTableAction('approve', $draft);

        $this->assertSame(ReviewReplyDraftStatus::APPROVED, $draft->refresh()->status);
        $this->assertSame($user->id, $draft->approved_by_user_id);

        Livewire::test(ListReviewReplyDrafts::class)
            ->callTableAction('needsApproval', $draft);

        $this->assertSame(ReviewReplyDraftStatus::NEEDS_APPROVAL, $draft->refresh()->status);

        Livewire::test(ListReviewReplyDrafts::class)
            ->callTableAction('reject', $draft, [
                'rejection_reason' => 'Needs a more specific response.',
            ]);

        $this->assertSame(ReviewReplyDraftStatus::REJECTED, $draft->refresh()->status);
        $this->assertSame('Needs a more specific response.', $draft->rejection_reason);

        Livewire::test(ListReviewReplyDrafts::class)
            ->callTableAction('reset', $draft);

        $this->assertSame(ReviewReplyDraftStatus::DRAFT, $draft->refresh()->status);

        Http::assertNothingSent();
    }

    private function createTenantIsolationFixture(array $tenantPermissions): array
    {
        $tenantA = $this->createTenant();
        $tenantB = $this->createTenant();
        $user = $this->createUser($tenantA, $tenantPermissions);

        return [$tenantA, $tenantB, $user];
    }

    private function createReviewForTenant($tenant): Review
    {
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
        ]);

        return Review::factory()->create([
            'location_id' => $location->id,
            'risk_score' => 25,
        ]);
    }

    private function createRiskAlertForTenant($tenant): ReviewRiskAlert
    {
        $review = $this->createReviewForTenant($tenant);

        return ReviewRiskAlert::factory()->create([
            'review_id' => $review->id,
            'category' => ReviewRiskCategory::RISKY_KEYWORD,
            'severity' => ReviewRiskSeverity::HIGH,
            'status' => ReviewRiskAlertStatus::OPEN,
        ]);
    }

    private function createReplyDraftForTenant($tenant): ReviewReplyDraft
    {
        $review = $this->createReviewForTenant($tenant);

        return ReviewReplyDraft::factory()->create([
            'review_id' => $review->id,
            'status' => ReviewReplyDraftStatus::DRAFT,
        ]);
    }

    private function setDashboardTenant($tenant): void
    {
        Filament::setCurrentPanel(
            Filament::getPanel('dashboard'),
        );

        Filament::setTenant($tenant);
    }
}
