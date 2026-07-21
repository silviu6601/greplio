<?php

namespace Tests\Feature;

use App\Constants\ReviewRiskAlertStatus;
use App\Constants\ReviewRiskCategory;
use App\Constants\ReviewRiskSeverity;
use App\Models\Location;
use App\Models\Review;
use App\Models\ReviewRiskAlert;
use Illuminate\Support\Facades\Storage;

class GreplioRiskAlertTriageTest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    public function test_force_regenerate_overwrites_stale_v1_with_v2(): void
    {
        [$tenant, $location] = $this->context();

        $review = Review::factory()->create([
            'tenant_id' => $tenant->id, 'location_id' => $location->id,
            'rating' => 2, 'review_text' => 'Food was cold.',
        ]);

        $alert = ReviewRiskAlert::factory()->create([
            'tenant_id' => $tenant->id, 'location_id' => $location->id,
            'review_id' => $review->id, 'severity' => ReviewRiskSeverity::MEDIUM,
            'status' => ReviewRiskAlertStatus::OPEN,
            'metadata' => ['risk_alert_triage' => [
                'version' => 'v1', 'biggest_risk_label' => 'Reputation risk',
                'severity' => 'high', 'recommended_next_step' => 'Old.',
                'why_this_alert_exists' => 'Old.', 'secondary_signals' => [],
                'public_reply_allowed' => false, 'human_review_required' => false,
                'source' => 'deterministic', 'model' => null, 'ai_reply_snapshot' => null,
                'quality_flags' => [],
            ]],
        ]);

        $this->artisan('greplio:regenerate-risk-alert-triage', [
            '--tenant' => $tenant->id, '--force' => true,
        ])->assertSuccessful();

        $alert->refresh();
        $triage = $alert->metadata['risk_alert_triage'] ?? null;
        $this->assertSame('v2', $triage['version']);
        $this->assertContains('replaced_stale_triage', $triage['quality_flags']);
    }

    public function test_sanitizer_fixes_stale_rating_only_metadata(): void
    {
        [$tenant, $location] = $this->context();
        $review = Review::factory()->create([
            'tenant_id' => $tenant->id, 'location_id' => $location->id,
            'rating' => 1, 'review_text' => '',
        ]);

        $alert = ReviewRiskAlert::factory()->create([
            'tenant_id' => $tenant->id, 'location_id' => $location->id,
            'review_id' => $review->id, 'severity' => ReviewRiskSeverity::LOW,
            'status' => ReviewRiskAlertStatus::OPEN,
            'metadata' => ['risk_alert_triage' => [
                'version' => 'v2', 'biggest_risk_label' => 'Reputation risk',
                'severity' => 'high', 'recommended_next_step' => 'Manager follow-up.',
                'why_this_alert_exists' => 'Bad.', 'secondary_signals' => [],
                'public_reply_allowed' => false, 'human_review_required' => false,
                'source' => 'deterministic', 'model' => null, 'ai_reply_snapshot' => null,
                'quality_flags' => [],
            ]],
        ]);

        $triage = $alert->getSavedTriageAttribute();
        $this->assertNotNull($triage);
        $this->assertSame('Low rating', $triage['biggest_risk_label']);
        $this->assertSame('low', $triage['severity']);
        $this->assertStringContainsString('Monitor', $triage['recommended_next_step']);
        $this->assertContains('sanitized_on_read', $triage['quality_flags']);
    }

    public function test_sanitizer_fixes_low_urgency_with_high_severity(): void
    {
        [$tenant, $location] = $this->context();
        $review = Review::factory()->create([
            'tenant_id' => $tenant->id, 'location_id' => $location->id,
            'rating' => 2, 'review_text' => 'OK.',
        ]);

        $alert = ReviewRiskAlert::factory()->create([
            'tenant_id' => $tenant->id, 'location_id' => $location->id,
            'review_id' => $review->id, 'severity' => ReviewRiskSeverity::LOW,
            'status' => ReviewRiskAlertStatus::OPEN,
            'metadata' => ['risk_alert_triage' => [
                'version' => 'v2', 'biggest_risk_label' => 'Reputation risk',
                'severity' => 'high', 'recommended_next_step' => 'Monitor only; low urgency.',
                'why_this_alert_exists' => 'Test.', 'secondary_signals' => [],
                'public_reply_allowed' => false, 'human_review_required' => false,
                'source' => 'deterministic', 'model' => null, 'ai_reply_snapshot' => null,
                'quality_flags' => [],
            ]],
        ]);

        $triage = $alert->getSavedTriageAttribute();
        $this->assertNotSame('high', $triage['severity']);
        $this->assertNotSame('Reputation risk', $triage['biggest_risk_label']);
        $this->assertContains('sanitized_on_read', $triage['quality_flags']);
    }

    public function test_empty_review_never_maps_to_reputation_risk(): void
    {
        [$tenant, $location] = $this->context();
        $review = Review::factory()->create([
            'tenant_id' => $tenant->id, 'location_id' => $location->id,
            'rating' => 1, 'review_text' => '',
        ]);

        ReviewRiskAlert::factory()->create([
            'tenant_id' => $tenant->id, 'location_id' => $location->id,
            'review_id' => $review->id, 'category' => ReviewRiskCategory::LOW_RATING,
            'severity' => ReviewRiskSeverity::LOW, 'status' => ReviewRiskAlertStatus::OPEN,
        ]);

        $this->artisan('greplio:regenerate-risk-alert-triage', [
            '--tenant' => $tenant->id, '--force' => true,
        ])->assertSuccessful();

        $alert = ReviewRiskAlert::query()->where('review_id', $review->id)->first();
        $triage = $alert->metadata['risk_alert_triage'] ?? null;
        $this->assertSame('Low rating', $triage['biggest_risk_label']);
        $this->assertSame('low', $triage['severity']);
        $this->assertStringContainsString('Monitor', $triage['recommended_next_step']);
    }

    public function test_food_complaint_gets_specific_action(): void
    {
        [$tenant, $location] = $this->context();
        $review = Review::factory()->create([
            'tenant_id' => $tenant->id, 'location_id' => $location->id,
            'rating' => 1, 'review_text' => 'The food was cold and tasteless.',
        ]);

        ReviewRiskAlert::factory()->create([
            'tenant_id' => $tenant->id, 'location_id' => $location->id,
            'review_id' => $review->id, 'category' => ReviewRiskCategory::LOW_RATING,
            'severity' => ReviewRiskSeverity::HIGH, 'status' => ReviewRiskAlertStatus::OPEN,
        ]);

        $this->artisan('greplio:regenerate-risk-alert-triage', [
            '--tenant' => $tenant->id, '--force' => true,
        ])->assertSuccessful();

        $alert = ReviewRiskAlert::query()->where('review_id', $review->id)->first();
        $triage = $alert->metadata['risk_alert_triage'] ?? null;
        $this->assertStringContainsString('food', strtolower($triage['recommended_next_step']));
    }

    public function test_yolkis_pattern_gets_specific_action(): void
    {
        [$tenant, $location] = $this->context();
        $review = Review::factory()->create([
            'tenant_id' => $tenant->id, 'location_id' => $location->id,
            'rating' => 1, 'review_text' => 'Yolkis Cabrera disaster, avoid this place.',
        ]);

        ReviewRiskAlert::factory()->create([
            'tenant_id' => $tenant->id, 'location_id' => $location->id,
            'review_id' => $review->id, 'category' => ReviewRiskCategory::RISKY_KEYWORD,
            'severity' => ReviewRiskSeverity::HIGH, 'status' => ReviewRiskAlertStatus::OPEN,
        ]);

        $this->artisan('greplio:regenerate-risk-alert-triage', [
            '--tenant' => $tenant->id, '--force' => true,
        ])->assertSuccessful();

        $alert = ReviewRiskAlert::query()->where('review_id', $review->id)->first();
        $triage = $alert->metadata['risk_alert_triage'] ?? null;
        $this->assertStringContainsString('Yolkis', $triage['recommended_next_step']);
    }

    public function test_reservation_issue_gets_specific_action(): void
    {
        [$tenant, $location] = $this->context();
        $review = Review::factory()->create([
            'tenant_id' => $tenant->id, 'location_id' => $location->id,
            'rating' => 1, 'review_text' => 'Overbooked. Waited an hour for our reservation.',
        ]);

        ReviewRiskAlert::factory()->create([
            'tenant_id' => $tenant->id, 'location_id' => $location->id,
            'review_id' => $review->id, 'category' => ReviewRiskCategory::LOW_RATING,
            'severity' => ReviewRiskSeverity::HIGH, 'status' => ReviewRiskAlertStatus::OPEN,
        ]);

        $this->artisan('greplio:regenerate-risk-alert-triage', [
            '--tenant' => $tenant->id, '--force' => true,
        ])->assertSuccessful();

        $alert = ReviewRiskAlert::query()->where('review_id', $review->id)->first();
        $triage = $alert->metadata['risk_alert_triage'] ?? null;
        $this->assertStringContainsString('reservation', strtolower($triage['recommended_next_step']));
    }

    public function test_scam_refund_gets_service_recovery_action(): void
    {
        [$tenant, $location] = $this->context();
        $review = Review::factory()->create([
            'tenant_id' => $tenant->id, 'location_id' => $location->id,
            'rating' => 1, 'review_text' => 'Complete scam. They overcharged me and refused refund.',
        ]);

        ReviewRiskAlert::factory()->create([
            'tenant_id' => $tenant->id, 'location_id' => $location->id,
            'review_id' => $review->id, 'category' => ReviewRiskCategory::RISKY_KEYWORD,
            'severity' => ReviewRiskSeverity::HIGH, 'status' => ReviewRiskAlertStatus::OPEN,
        ]);

        $this->artisan('greplio:regenerate-risk-alert-triage', [
            '--tenant' => $tenant->id, '--force' => true,
        ])->assertSuccessful();

        $alert = ReviewRiskAlert::query()->where('review_id', $review->id)->first();
        $triage = $alert->metadata['risk_alert_triage'] ?? null;
        $this->assertStringContainsString('refund', strtolower($triage['recommended_next_step']));
    }

    public function test_short_complaint_does_not_become_critical(): void
    {
        [$tenant, $location] = $this->context();
        $review = Review::factory()->create([
            'tenant_id' => $tenant->id, 'location_id' => $location->id,
            'rating' => 1, 'review_text' => 'Slow, poor, service. Extremely loud, could barely hear. Never again.',
        ]);

        ReviewRiskAlert::factory()->create([
            'tenant_id' => $tenant->id, 'location_id' => $location->id,
            'review_id' => $review->id, 'category' => ReviewRiskCategory::LOW_RATING,
            'severity' => ReviewRiskSeverity::HIGH, 'status' => ReviewRiskAlertStatus::OPEN,
        ]);

        $this->artisan('greplio:regenerate-risk-alert-triage', [
            '--tenant' => $tenant->id, '--force' => true,
        ])->assertSuccessful();

        $alert = ReviewRiskAlert::query()->where('review_id', $review->id)->first();
        $triage = $alert->metadata['risk_alert_triage'] ?? null;
        $this->assertNotSame('critical', $triage['severity']);
    }

    public function test_public_reply_allowed_follows_actual_settings(): void
    {
        [$tenant, $location] = $this->context();
        $review = Review::factory()->create([
            'tenant_id' => $tenant->id, 'location_id' => $location->id,
            'rating' => 3, 'review_text' => 'Fine.',
        ]);

        ReviewRiskAlert::factory()->create([
            'tenant_id' => $tenant->id, 'location_id' => $location->id,
            'review_id' => $review->id, 'severity' => ReviewRiskSeverity::LOW,
            'status' => ReviewRiskAlertStatus::OPEN,
        ]);

        $this->artisan('greplio:regenerate-risk-alert-triage', [
            '--tenant' => $tenant->id, '--force' => true,
        ])->assertSuccessful();

        $alert = ReviewRiskAlert::query()->where('review_id', $review->id)->first();
        $triage = $alert->metadata['risk_alert_triage'] ?? null;
        $this->assertFalse($triage['public_reply_allowed']);
        $this->assertContains('ai_drafts_disabled', $triage['quality_flags']);
    }

    private function context(): array
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Test Location']);

        return [$tenant, $location];
    }
}
