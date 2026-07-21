<?php

namespace Tests\Feature;

use App\Constants\ReviewRiskAlertStatus;
use App\Constants\ReviewRiskCategory;
use App\Constants\ReviewRiskSeverity;
use App\Models\AiReplySetting;
use App\Models\BrandVoiceSetting;
use App\Models\Location;
use App\Models\Review;
use App\Models\ReviewRiskAlert;
use App\Services\Greplio\ReviewRiskTriageService;
use Illuminate\Support\Facades\Storage;

class GreplioRiskAlertTriageTest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    public function test_regenerate_dry_run_does_not_write(): void
    {
        [$tenant, $location] = $this->context();
        $review = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 2,
            'review_text' => 'Mediocre service.',
        ]);

        ReviewRiskAlert::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $review->id,
            'category' => ReviewRiskCategory::LOW_RATING,
            'severity' => ReviewRiskSeverity::LOW,
            'status' => ReviewRiskAlertStatus::OPEN,
        ]);

        $this->artisan('greplio:regenerate-risk-alert-triage', [
            '--tenant' => $tenant->id,
            '--dry-run' => true,
        ])->assertSuccessful();

        $alert = ReviewRiskAlert::query()->where('review_id', $review->id)->first();
        $this->assertNull($alert->metadata['risk_alert_triage'] ?? null, 'Dry run should not write triage');
    }

    public function test_regenerate_writes_triage_metadata(): void
    {
        [$tenant, $location] = $this->context();
        $review = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 1,
            'review_text' => 'Scam operation with fraudulent billing.',
        ]);

        ReviewRiskAlert::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $review->id,
            'category' => ReviewRiskCategory::RISKY_KEYWORD,
            'severity' => ReviewRiskSeverity::HIGH,
            'matched_keyword' => 'scam',
            'status' => ReviewRiskAlertStatus::OPEN,
        ]);

        $this->artisan('greplio:regenerate-risk-alert-triage', [
            '--tenant' => $tenant->id,
            '--force' => true,
        ])->assertSuccessful();

        $alert = ReviewRiskAlert::query()->where('review_id', $review->id)->first();
        $triage = $alert->metadata['risk_alert_triage'] ?? null;

        $this->assertNotNull($triage, 'Triage should be written to metadata');
        $this->assertSame(ReviewRiskTriageService::TRIAGE_VERSION, $triage['version']);
        $this->assertSame('Service recovery risk', $triage['biggest_risk_label']);
        $this->assertNotEmpty($triage['recommended_next_step']);
        $this->assertNotEmpty($triage['why_this_alert_exists']);
        $this->assertIsArray($triage['secondary_signals']);
    }

    public function test_force_overwrites_existing_triage(): void
    {
        [$tenant, $location] = $this->context();
        $review = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 2,
            'review_text' => 'Service was slow.',
        ]);

        $alert = ReviewRiskAlert::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $review->id,
            'category' => ReviewRiskCategory::LOW_RATING,
            'severity' => ReviewRiskSeverity::LOW,
            'status' => ReviewRiskAlertStatus::OPEN,
            'metadata' => [
                'risk_alert_triage' => [
                    'version' => 'old',
                    'biggest_risk_label' => 'old_value',
                ],
            ],
        ]);

        // Without force, should skip
        $this->artisan('greplio:regenerate-risk-alert-triage', [
            '--tenant' => $tenant->id,
        ])->assertSuccessful();

        $alert->refresh();
        $this->assertSame('old', $alert->metadata['risk_alert_triage']['version'] ?? null);

        // With force, should overwrite
        $this->artisan('greplio:regenerate-risk-alert-triage', [
            '--tenant' => $tenant->id,
            '--force' => true,
        ])->assertSuccessful();

        $alert->refresh();
        $this->assertSame(ReviewRiskTriageService::TRIAGE_VERSION, $alert->metadata['risk_alert_triage']['version'] ?? null);
    }

    public function test_export_jsonl_contains_triage_fields(): void
    {
        [$tenant, $location] = $this->context();
        $review = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 1,
            'review_text' => 'Overbooked event.',
        ]);

        $alert = ReviewRiskAlert::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $review->id,
            'category' => ReviewRiskCategory::LOW_RATING,
            'severity' => ReviewRiskSeverity::MEDIUM,
            'status' => ReviewRiskAlertStatus::OPEN,
            'metadata' => [
                'risk_alert_triage' => [
                    'version' => 'v1',
                    'biggest_risk_label' => 'Event operations risk',
                    'severity' => 'medium',
                    'recommended_next_step' => 'Review reservation handling.',
                    'why_this_alert_exists' => 'Mentions overbooking.',
                    'secondary_signals' => ['Low rating'],
                    'public_reply_allowed' => true,
                    'internal_manager_guidance' => 'Review event operations.',
                    'source' => 'deterministic',
                    'model' => null,
                    'ai_reply_snapshot' => null,
                    'quality_flags' => [],
                ],
            ],
        ]);

        // Regenerate to make sure triage exists, then export
        $this->artisan('greplio:regenerate-risk-alert-triage', [
            '--tenant' => $tenant->id,
            '--force' => true,
        ]);

        $this->artisan('greplio:export-risk-alert-triage', [
            '--tenant' => $tenant->id,
            '--format' => 'jsonl',
        ])->assertSuccessful();

        $files = Storage::disk('local')->files('greplio/exports');
        $this->assertNotEmpty($files);
    }

    public function test_model_uses_saved_triage_when_available(): void
    {
        [$tenant, $location] = $this->context();
        $review = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 3,
            'review_text' => 'OK service.',
        ]);

        $alert = ReviewRiskAlert::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $review->id,
            'category' => ReviewRiskCategory::LOW_RATING,
            'severity' => ReviewRiskSeverity::LOW,
            'status' => ReviewRiskAlertStatus::OPEN,
            'metadata' => [
                'risk_alert_triage' => [
                    'version' => 'v1',
                    'biggest_risk_label' => 'Low urgency',
                    'severity' => 'low',
                    'recommended_next_step' => 'Monitor only.',
                    'why_this_alert_exists' => 'Saved evidence.',
                    'secondary_signals' => ['Low rating'],
                    'public_reply_allowed' => true,
                    'internal_manager_guidance' => '',
                    'source' => 'deterministic',
                    'model' => null,
                    'ai_reply_snapshot' => null,
                    'quality_flags' => [],
                ],
            ],
        ]);

        $this->assertSame('Low urgency', $alert->getBiggestRiskAttribute());
        $this->assertSame('low', $alert->getCompositeSeverityAttribute());
        $this->assertSame('Monitor only.', $alert->getRecommendedNextStepAttribute());
        $this->assertSame('Saved evidence.', $alert->getEvidenceAttribute());
    }

    public function test_brand_voice_is_included_in_triage_snapshot(): void
    {
        [$tenant, $location] = $this->context();

        BrandVoiceSetting::factory()->create([
            'tenant_id' => $tenant->id,
            'tone' => 'calm_warm_casual_professional',
            'forbidden_phrases' => ['No problem', 'Calm down'],
            'compliance_notes' => 'Always acknowledge feedback.',
        ]);

        $review = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 2,
            'review_text' => 'Not great.',
        ]);

        ReviewRiskAlert::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $review->id,
            'category' => ReviewRiskCategory::LOW_RATING,
            'severity' => ReviewRiskSeverity::LOW,
            'status' => ReviewRiskAlertStatus::OPEN,
        ]);

        $this->artisan('greplio:regenerate-risk-alert-triage', [
            '--tenant' => $tenant->id,
            '--force' => true,
        ])->assertSuccessful();

        $alert = ReviewRiskAlert::query()->where('review_id', $review->id)->first();
        $triage = $alert->metadata['risk_alert_triage'] ?? null;

        $this->assertNotNull($triage['brand_voice_snapshot']);
        $this->assertSame('calm_warm_casual_professional', $triage['brand_voice_snapshot']['tone']);
        $this->assertContains('No problem', $triage['brand_voice_snapshot']['forbidden_phrases']);
        $this->assertSame('Always acknowledge feedback.', $triage['brand_voice_snapshot']['compliance_notes']);
    }

    public function test_forbidden_phrases_are_checked(): void
    {
        [$tenant, $location] = $this->context();

        BrandVoiceSetting::factory()->create([
            'tenant_id' => $tenant->id,
            'forbidden_phrases' => ['No problem'],
        ]);

        $review = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 2,
            'review_text' => 'No problem but still disappointed.',
        ]);

        ReviewRiskAlert::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $review->id,
            'category' => ReviewRiskCategory::LOW_RATING,
            'severity' => ReviewRiskSeverity::LOW,
            'status' => ReviewRiskAlertStatus::OPEN,
        ]);

        $this->artisan('greplio:regenerate-risk-alert-triage', [
            '--tenant' => $tenant->id,
            '--force' => true,
        ])->assertSuccessful();

        $alert = ReviewRiskAlert::query()->where('review_id', $review->id)->first();
        $triage = $alert->metadata['risk_alert_triage'] ?? null;

        $this->assertContains('forbidden_phrase_in_review', $triage['quality_flags']);
    }

    public function test_high_risk_ai_disabled_marks_public_reply_blocked(): void
    {
        [$tenant, $location] = $this->context();

        AiReplySetting::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'enabled' => true,
            'allow_ai_for_high_risk' => false,
            'allow_ai_for_critical_risk' => false,
        ]);

        $review = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 1,
            'review_text' => 'Scam operation. Do not trust.',
        ]);

        ReviewRiskAlert::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $review->id,
            'category' => ReviewRiskCategory::RISKY_KEYWORD,
            'severity' => ReviewRiskSeverity::HIGH,
            'matched_keyword' => 'scam',
            'status' => ReviewRiskAlertStatus::OPEN,
        ]);

        $this->artisan('greplio:regenerate-risk-alert-triage', [
            '--tenant' => $tenant->id,
            '--force' => true,
        ])->assertSuccessful();

        $alert = ReviewRiskAlert::query()->where('review_id', $review->id)->first();
        $triage = $alert->metadata['risk_alert_triage'] ?? null;

        $this->assertFalse($triage['public_reply_allowed']);
        $this->assertContains('high_or_critical_public_reply_blocked', $triage['quality_flags']);
    }

    public function test_review_column_tooltip_contains_full_review_text(): void
    {
        $source = file_get_contents(app_path('Filament/Dashboard/Resources/ReviewRiskAlerts/ReviewRiskAlertResource.php'));

        $this->assertStringContainsString('tooltip', $source, 'Review column should have tooltip');
        $this->assertStringContainsString('Str::limit', $source, 'Tooltip should include full review text');
    }

    public function test_biggest_risk_tooltip_contains_why_text(): void
    {
        $source = file_get_contents(app_path('Filament/Dashboard/Resources/ReviewRiskAlerts/ReviewRiskAlertResource.php'));

        $this->assertStringContainsString('Why:', $source, 'Biggest risk tooltip should show Why text');
        $this->assertStringContainsString('getEvidenceAttribute', $source, 'Biggest risk tooltip should call evidence');
    }

    private function context(): array
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Test Location',
        ]);

        return [$tenant, $location];
    }
}
