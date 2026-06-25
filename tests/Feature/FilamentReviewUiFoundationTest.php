<?php

namespace Tests\Feature;

use App\Constants\ReviewReplyDraftStatus;
use App\Constants\ReviewReportabilityStatus;
use App\Constants\ReviewRiskAlertStatus;
use App\Constants\ReviewRiskCategory;
use App\Constants\ReviewRiskSeverity;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\ReviewReplyDrafts\Pages\ListReviewReplyDrafts;
use App\Filament\Dashboard\Resources\ReviewReplyDrafts\ReviewReplyDraftResource;
use App\Filament\Dashboard\Resources\ReviewReportabilityAnalyses\ReviewReportabilityAnalysisResource;
use App\Filament\Dashboard\Resources\ReviewRiskAlerts\ReviewRiskAlertResource;
use App\Filament\Dashboard\Resources\Reviews\Pages\ListReviews;
use App\Filament\Dashboard\Resources\Reviews\ReviewResource;
use App\Models\Location;
use App\Models\Review;
use App\Models\ReviewAnalysisResult;
use App\Models\ReviewReplyDraft;
use App\Models\ReviewReportabilityAnalysis;
use App\Models\ReviewRiskAlert;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use ReflectionClass;

class FilamentReviewUiFoundationTest extends FeatureTest
{
    public function test_reviews_table_default_view_is_a_customer_facing_review_inbox(): void
    {
        Http::fake();

        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEWS,
        ]);
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Downtown Office',
        ]);
        $olderReview = Review::factory()->create([
            'location_id' => $location->id,
            'provider_slug' => 'dataforseo',
            'reviewer_name' => 'Private Reviewer',
            'review_text' => '',
            'rating' => 2,
            'reviewed_at' => now()->subDays(2),
            'is_answered' => true,
            'has_owner_answer' => true,
        ]);
        $newerReview = Review::factory()->create([
            'location_id' => $location->id,
            'provider_slug' => 'dataforseo',
            'reviewer_name' => 'Hidden Customer',
            'review_text' => 'Newest visible review text.',
            'rating' => 5,
            'reviewed_at' => now(),
        ]);

        ReviewAnalysisResult::factory()->create([
            'review_id' => $newerReview->id,
            'risk_level' => 'medium',
            'reply_needed' => true,
            'analyzed_at' => now(),
        ]);
        ReviewAnalysisResult::factory()->create([
            'review_id' => $olderReview->id,
            'risk_level' => 'critical',
            'reply_needed' => true,
            'analyzed_at' => now(),
        ]);
        ReviewReportabilityAnalysis::factory()->create([
            'review_id' => $newerReview->id,
            'status' => ReviewReportabilityStatus::POSSIBLY_REPORTABLE,
        ]);

        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        Livewire::test(ListReviews::class)
            ->assertSee('Location')
            ->assertSee('Rating')
            ->assertSee('Review')
            ->assertSee('Analysis Risk')
            ->assertSee('Reportability')
            ->assertSee('Reply Needed')
            ->assertSee('Actions')
            ->assertSee('Downtown Office')
            ->assertSee('Newest visible review text.')
            ->assertSee('No written review')
            ->assertSee('Medium')
            ->assertSee('Critical')
            ->assertSee('Possible issue')
            ->assertSee('Not checked')
            ->assertSee('Yes')
            ->assertSee('No')
            ->assertSeeInOrder(['Newest visible review text.', 'No written review'])
            ->assertDontSee('Private Reviewer')
            ->assertDontSee('Hidden Customer')
            ->assertDontSee('dataforseo')
            ->assertDontSee('Check reportability')
            ->assertDontSee('Reportability: possible');

        Http::assertNothingSent();
    }

    public function test_reviews_table_columns_badges_and_actions_are_configured_for_default_inbox(): void
    {
        $source = file_get_contents((new ReflectionClass(ReviewResource::class))->getFileName());

        $this->assertMatchesRegularExpression(
            "/TextColumn::make\\('location\\.name'\\).*TextColumn::make\\('rating'\\).*TextColumn::make\\('review_text'\\).*TextColumn::make\\('latestAnalysisResult\\.risk_level'\\).*TextColumn::make\\('latestReportabilityAnalysis\\.status'\\).*TextColumn::make\\('reply_needed_display'\\).*ActionGroup::make/s",
            $source,
        );

        foreach ([
            "->label(__('Source'))",
            '->toggleable(isToggledHiddenByDefault: true)',
            "TextColumn::make('reviewer_name')",
            "TextColumn::make('reviewed_at')",
            "IconColumn::make('is_answered')",
            "IconColumn::make('is_risky')",
            "TextColumn::make('risk_score')",
            "TextColumn::make('sentiment')",
            "TextColumn::make('latestAnalysisResult.analyzed_at')",
            "defaultSort('reviewed_at', 'desc')",
            'No written review',
            'self::analysisRiskLabel',
            'self::analysisRiskColor',
            "'low' => 'success'",
            "'medium' => 'warning'",
            "'critical', 'high' => 'danger'",
            "default => 'gray'",
            'self::reportabilityLabel',
            'Possible issue',
            'Checked',
            'Not checked',
            'Not reportable',
            'self::replyNeededLabel',
            'ActionGroup::make',
            "->label(__('Actions'))",
            "->icon('heroicon-o-ellipsis-vertical')",
            '->iconButton()',
            'ViewAction::make()',
            "Action::make('openOriginalReview')",
            "Action::make('viewReplyDrafts')",
            'DeleteAction::make()',
            "auth()->user()?->can('delete', \$record)",
        ] as $expected) {
            $this->assertStringContainsString($expected, $source);
        }

        foreach ([
            "Action::make('checkReportability')",
            "Action::make('viewReportability')",
            'ReviewReportabilityService $service',
            'Reportability: possible',
            'Possible policy issue',
            'Human review needed',
            "TextColumn::make('status')",
            "->label(__('Provider'))",
        ] as $unexpected) {
            $this->assertStringNotContainsString($unexpected, $source);
        }
    }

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

    public function test_review_management_resources_have_clear_default_tables_navigation_and_grouped_actions(): void
    {
        $reviewsSource = file_get_contents((new ReflectionClass(ReviewResource::class))->getFileName());
        $replyDraftsSource = file_get_contents((new ReflectionClass(ReviewReplyDraftResource::class))->getFileName());
        $riskAlertsSource = file_get_contents((new ReflectionClass(ReviewRiskAlertResource::class))->getFileName());
        $reportabilitySource = file_get_contents((new ReflectionClass(ReviewReportabilityAnalysisResource::class))->getFileName());

        $this->assertMatchesRegularExpression('/ReviewResource.*navigationSort = 10/s', $reviewsSource);
        $this->assertMatchesRegularExpression('/ReviewReplyDraftResource.*navigationSort = 20/s', $replyDraftsSource);
        $this->assertMatchesRegularExpression('/ReviewRiskAlertResource.*navigationSort = 30/s', $riskAlertsSource);
        $this->assertMatchesRegularExpression('/ReviewReportabilityAnalysisResource.*navigationSort = 40/s', $reportabilitySource);

        $this->assertMatchesRegularExpression("/TextColumn::make\\('location\\.name'\\).*TextColumn::make\\('review\\.rating'\\).*TextColumn::make\\('review\\.review_text'\\).*TextColumn::make\\('draft_text'\\).*TextColumn::make\\('status'\\).*ActionGroup::make/s", $replyDraftsSource);
        $this->assertStringContainsString('No written review', $replyDraftsSource);
        $this->assertStringContainsString('Shows the current review state for this AI-assisted reply draft.', $replyDraftsSource);
        $this->assertStringContainsString('Needs approval', $replyDraftsSource);
        $this->assertStringContainsString('Ready', $replyDraftsSource);
        $this->assertStringContainsString('Reviewed', $replyDraftsSource);
        $this->assertStringContainsString('Needs edit', $replyDraftsSource);
        $this->assertStringContainsString("->label(__('Actions'))", $replyDraftsSource);
        $this->assertStringContainsString('Delete Draft', $replyDraftsSource);

        $this->assertMatchesRegularExpression("/TextColumn::make\\('location\\.name'\\).*TextColumn::make\\('review\\.review_text'\\).*TextColumn::make\\('category'\\).*TextColumn::make\\('severity'\\).*TextColumn::make\\('status'\\).*TextColumn::make\\('created_at'\\).*ActionGroup::make/s", $riskAlertsSource);
        $this->assertStringContainsString('No review text available', $riskAlertsSource);
        $this->assertStringContainsString('Severity estimates how urgently this issue may need attention.', $riskAlertsSource);
        $this->assertStringContainsString('Brand risk', $riskAlertsSource);
        $this->assertStringContainsString('Compliance concern', $riskAlertsSource);
        $this->assertStringContainsString('Keyword match', $riskAlertsSource);
        $this->assertStringContainsString("Action::make('openOriginalReview')", $riskAlertsSource);
        $this->assertStringContainsString("Action::make('viewReplyDrafts')", $riskAlertsSource);
        $this->assertStringContainsString("->label(__('Actions'))", $riskAlertsSource);

        $this->assertMatchesRegularExpression("/TextColumn::make\\('location\\.name'\\).*TextColumn::make\\('rating'\\).*TextColumn::make\\('review\\.review_text'\\).*TextColumn::make\\('status'\\).*TextColumn::make\\('recommended_policy_category'\\).*TextColumn::make\\('confidence_level'\\).*TextColumn::make\\('recommended_google_reason'\\).*TextColumn::make\\('report_status'\\).*ActionGroup::make/s", $reportabilitySource);
        $this->assertStringContainsString('Google Reason', $reportabilitySource);
        $this->assertStringContainsString('The Google policy reason that may apply.', $reportabilitySource);
        $this->assertStringContainsString('Manual Report Status', $reportabilitySource);
        $this->assertStringContainsString('Tracks whether your team has reported or resolved this item.', $reportabilitySource);
        $this->assertStringContainsString('Likely reportable', $reportabilitySource);
        $this->assertStringContainsString('Possibly reportable', $reportabilitySource);
        $this->assertStringContainsString('Human review', $reportabilitySource);
        $this->assertStringContainsString('Not reported', $reportabilitySource);
        $this->assertStringContainsString('Needs follow-up', $reportabilitySource);
        $this->assertStringContainsString('reportStatusColor', $reportabilitySource);
        $this->assertStringContainsString('markRemovedResolvedAction', $reportabilitySource);
        $this->assertStringContainsString('Mark Removed / Resolved', $reportabilitySource);
        $this->assertStringContainsString("->label(__('Actions'))", $reportabilitySource);
        $this->assertStringContainsString('toggleable(isToggledHiddenByDefault: true)', $reportabilitySource);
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
