<?php

namespace Tests\Feature;

use App\Constants\ReviewRiskAlertStatus;
use App\Constants\ReviewRiskCategory;
use App\Constants\ReviewRiskSeverity;
use App\Models\AiReplySetting;
use App\Models\BrandVoiceSetting;
use App\Models\IndustryOnboardingSetting;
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

    public function test_default_export_has_unique_review_id_rows(): void
    {
        [$tenant, $location] = $this->context();

        $review = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 1,
            'review_text' => 'Scam operation.',
        ]);

        // Create 3 alerts for the same review
        for ($i = 0; $i < 3; $i++) {
            ReviewRiskAlert::factory()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $location->id,
                'review_id' => $review->id,
                'category' => ReviewRiskCategory::RISKY_KEYWORD,
                'severity' => ReviewRiskSeverity::HIGH,
                'status' => ReviewRiskAlertStatus::OPEN,
                'metadata' => [
                    'risk_alert_triage' => [
                        'version' => 'v1',
                        'biggest_risk_label' => 'Service recovery risk',
                        'severity' => 'high',
                        'recommended_next_step' => 'Check refund.',
                        'why_this_alert_exists' => 'Scam wording.',
                        'secondary_signals' => ['Keyword match'],
                        'public_reply_allowed' => true,
                        'human_review_required' => true,
                        'source' => 'deterministic',
                        'model' => null,
                        'ai_reply_snapshot' => null,
                        'quality_flags' => [],
                    ],
                ],
            ]);
        }

        $this->artisan('greplio:export-risk-alert-triage', [
            '--tenant' => $tenant->id,
            '--format' => 'jsonl',
        ])->assertSuccessful();

        $files = Storage::disk('local')->files('greplio/exports');
        $this->assertNotEmpty($files);

        $content = Storage::disk('local')->get($files[0]);
        $lines = array_filter(explode("\n", $content));
        $this->assertCount(1, $lines, 'Default export should have one row per review');

        $row = json_decode($lines[0], true);
        $this->assertSame($review->id, $row['review_id']);
        $this->assertCount(3, $row['alert_ids']);
        $this->assertSame(3, $row['grouped_alert_count']);
    }

    public function test_raw_export_can_include_per_alert_rows(): void
    {
        [$tenant, $location] = $this->context();

        $review = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 1,
            'review_text' => 'Test.',
        ]);

        ReviewRiskAlert::factory()->count(2)->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $review->id,
            'category' => ReviewRiskCategory::LOW_RATING,
            'severity' => ReviewRiskSeverity::LOW,
            'status' => ReviewRiskAlertStatus::OPEN,
        ]);

        $this->artisan('greplio:export-risk-alert-triage', [
            '--tenant' => $tenant->id,
            '--format' => 'jsonl',
            '--raw-alerts' => true,
        ])->assertSuccessful();

        $files = Storage::disk('local')->files('greplio/exports');
        $content = Storage::disk('local')->get($files[0]);
        $lines = array_filter(explode("\n", $content));
        $this->assertCount(2, $lines, 'Raw export should have one row per alert');
    }

    public function test_rating_only_review_maps_to_low_rating_and_low_severity(): void
    {
        [$tenant, $location] = $this->context();

        $review = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 1,
            'review_text' => '',
        ]);

        $alert = ReviewRiskAlert::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $review->id,
            'category' => ReviewRiskCategory::LOW_RATING,
            'severity' => ReviewRiskSeverity::LOW,
            'status' => ReviewRiskAlertStatus::OPEN,
        ]);

        $biggestRisk = $alert->getBiggestRiskAttribute();

        $this->assertSame('Low rating', $biggestRisk, 'Rating-only must be Low rating');
        $this->assertNotSame('Reputation risk', $biggestRisk);
        $this->assertNotSame('Service recovery risk', $biggestRisk);
        $this->assertNotSame('Staff/service risk', $biggestRisk);
    }

    public function test_rating_only_never_exports_as_reputation_risk(): void
    {
        [$tenant, $location] = $this->context();

        $review = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 1,
            'review_text' => '',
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

        $this->artisan('greplio:export-risk-alert-triage', [
            '--tenant' => $tenant->id,
            '--format' => 'jsonl',
        ])->assertSuccessful();

        $files = Storage::disk('local')->files('greplio/exports');
        $content = Storage::disk('local')->get($files[0]);
        $row = json_decode(explode("\n", $content)[0], true);

        $this->assertSame('Low rating', $row['biggest_risk_label']);
        $this->assertSame('low', $row['severity']);
    }

    public function test_brand_voice_business_type_is_loaded_and_exported(): void
    {
        [$tenant, $location] = $this->context();

        BrandVoiceSetting::factory()->create([
            'tenant_id' => $tenant->id,
            'tone' => 'calm_warm_casual_professional',
        ]);

        IndustryOnboardingSetting::factory()->create([
            'tenant_id' => $tenant->id,
            'industry' => 'bar_pub',
        ]);

        $review = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 2,
            'review_text' => 'OK service.',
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

        $this->artisan('greplio:export-risk-alert-triage', [
            '--tenant' => $tenant->id,
            '--format' => 'jsonl',
        ])->assertSuccessful();

        $files = Storage::disk('local')->files('greplio/exports');
        $content = Storage::disk('local')->get($files[0]);
        $row = json_decode(array_filter(explode("\n", $content))[0], true);

        $this->assertSame('bar_pub', $row['brand_voice_business_type']);
        $this->assertSame('Bar / Pub', $row['brand_voice_business_type_label']);
        $this->assertSame('calm_warm_casual_professional', $row['brand_voice_tone']);
    }

    public function test_public_reply_allowed_true_for_medium_when_ai_enabled(): void
    {
        [$tenant, $location] = $this->context();

        AiReplySetting::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'enabled' => true,
            'allow_ai_for_high_risk' => true,
            'allow_ai_for_critical_risk' => true,
        ]);

        $review = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 3,
            'review_text' => 'Fine service, nothing special.',
        ]);

        ReviewRiskAlert::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $review->id,
            'category' => ReviewRiskCategory::LOW_RATING,
            'severity' => ReviewRiskSeverity::MEDIUM,
            'status' => ReviewRiskAlertStatus::OPEN,
        ]);

        $this->artisan('greplio:regenerate-risk-alert-triage', [
            '--tenant' => $tenant->id,
            '--force' => true,
        ])->assertSuccessful();

        $alert = ReviewRiskAlert::query()->where('review_id', $review->id)->first();
        $triage = $alert->metadata['risk_alert_triage'] ?? null;

        $this->assertTrue($triage['public_reply_allowed'], 'Medium severity with AI enabled should allow public reply');
    }

    public function test_public_reply_allowed_true_for_high_when_high_risk_ai_enabled(): void
    {
        [$tenant, $location] = $this->context();

        AiReplySetting::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'enabled' => true,
            'allow_ai_for_high_risk' => true,
            'allow_ai_for_critical_risk' => false,
        ]);

        $review = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 1,
            'review_text' => 'Scam operation.',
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

        $this->assertTrue($triage['public_reply_allowed'], 'High severity with high-risk AI enabled');
        $this->assertNotContains('high_public_reply_blocked', $triage['quality_flags']);
    }

    public function test_public_reply_allowed_false_for_critical_when_critical_ai_disabled(): void
    {
        [$tenant, $location] = $this->context();

        AiReplySetting::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'enabled' => true,
            'allow_ai_for_high_risk' => true,
            'allow_ai_for_critical_risk' => false,
        ]);

        $review = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 1,
            'review_text' => 'This place is dangerous and discriminatory.',
        ]);

        ReviewRiskAlert::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $review->id,
            'category' => ReviewRiskCategory::RISKY_KEYWORD,
            'severity' => ReviewRiskSeverity::CRITICAL,
            'matched_keyword' => 'dangerous',
            'status' => ReviewRiskAlertStatus::OPEN,
        ]);

        $this->artisan('greplio:regenerate-risk-alert-triage', [
            '--tenant' => $tenant->id,
            '--force' => true,
        ])->assertSuccessful();

        $alert = ReviewRiskAlert::query()->where('review_id', $review->id)->first();
        $triage = $alert->metadata['risk_alert_triage'] ?? null;

        $this->assertFalse($triage['public_reply_allowed']);
        $this->assertContains('critical_public_reply_blocked', $triage['quality_flags']);
    }

    public function test_quality_flags_distinguish_high_vs_critical_block(): void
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
            'review_text' => 'Scam and fraud.',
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

        $this->assertContains('high_public_reply_blocked', $triage['quality_flags']);
        $this->assertNotContains('critical_public_reply_blocked', $triage['quality_flags']);
    }

    public function test_human_review_required_when_always_review(): void
    {
        [$tenant, $location] = $this->context();

        AiReplySetting::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'enabled' => true,
            'approval_mode' => AiReplySetting::APPROVAL_ALWAYS_REVIEW,
            'allow_ai_for_high_risk' => true,
            'allow_ai_for_critical_risk' => true,
        ]);

        $review = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 4,
            'review_text' => 'Great service.',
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

        $this->assertTrue($triage['human_review_required']);
        $this->assertContains('human_review_required', $triage['quality_flags']);
    }

    public function test_no_ai_call_during_render(): void
    {
        $source = file_get_contents(app_path('Filament/Dashboard/Resources/ReviewRiskAlerts/ReviewRiskAlertResource.php'));

        $this->assertStringNotContainsString('OpenAI', $source, 'No AI calls in table render');
        $this->assertStringNotContainsString('openai', strtolower($source));
        $this->assertStringNotContainsString('chat/completions', $source);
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
