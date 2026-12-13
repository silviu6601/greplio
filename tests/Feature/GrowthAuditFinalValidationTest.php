<?php

namespace Tests\Feature;

use App\Services\Prospects\GeographicRankingScanService;
use App\Services\Prospects\MeasurementPreflight;
use App\Services\Prospects\ProfileReadinessScore;
use App\Services\Prospects\ReviewReplyDraftService;
use App\Services\Prospects\ReviewThemeService;
use ReflectionMethod;
use Tests\TestCase;

class GrowthAuditFinalValidationTest extends TestCase
{
    public function test_a_cold_atmosphere_never_becomes_advice_about_heating(): void
    {
        $verify = fn (string $review): array => app(ReviewThemeService::class)->verified([
            'themes' => [['sentiment' => 'complaint', 'theme' => 'unwelcoming atmosphere', 'review_ids' => ['r1'], 'excerpt_id' => 'r1', 'excerpt' => '', 'excerpt_english' => '']],
            'recommendations' => [['theme' => 'unwelcoming atmosphere', 'action' => 'Check the heating and lighting.']],
        ], ['r1' => ['rating' => 2, 'date' => '2020-12-31', 'text' => $review]]);

        $this->assertSame([], $verify('atmosfera foarte închisă, rece. Berea rece e ok.')['recommendations']);
        $this->assertCount(1, $verify('Era frig înăuntru și foarte întuneric.')['recommendations']);
    }

    public function test_replies_that_only_file_the_comment_are_withheld(): void
    {
        $service = app(ReviewReplyDraftService::class);

        $this->assertFalse($service->isSafe('Am citit comentariul dumneavoastră și am notat acest aspect.'));
        $this->assertFalse($service->isSafe('Thank you. We have noted your comments.'));
        $this->assertTrue($service->isSafe('Ne pare rău că ați așteptat și ați plecat cu un gust amar.'));
        $this->assertTrue($service->isSafe($service->neutralReply('ro')['reply']));
        $this->assertTrue($service->isSafe($service->neutralReply('en')['reply']));
    }

    public function test_a_contact_field_the_source_never_returned_is_not_counted_as_blank(): void
    {
        $score = new ReflectionMethod(ProfileReadinessScore::class, 'contactScore');
        $service = app(ProfileReadinessScore::class);

        $this->assertSame(0.0, $score->invoke($service, ['phone' => null, 'website' => null, 'work_hours' => null], true));
        $this->assertNull($score->invoke($service, ['address' => '1 Main St'], true));
        $this->assertSame(100.0, $score->invoke($service, ['phone' => '+1 312 555 0100'], true));
    }

    public function test_comparison_fingerprint_covers_every_request_setting(): void
    {
        $configuration = app(MeasurementPreflight::class)->assert(
            ['place_id' => 'place-1', 'country_code' => 'US'], 'US', 'en', 'dentist', [41.88, -87.63], 1000, 49, 20,
        );

        foreach (['map_zoom', 'measurement_version', 'depth', 'device', 'os', ...array_keys(GeographicRankingScanService::REQUEST_RULES)] as $setting) {
            $this->assertArrayHasKey($setting, $configuration);
        }
    }
}
