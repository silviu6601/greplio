<?php

namespace Tests\Unit;

use App\Services\ProfileOptimization\Score\Assessment\GrowthPriorities;
use App\Services\ProfileOptimization\Score\Assessment\ProfileAssessment;
use App\Services\ProfileOptimization\Score\Assessment\ProfileAssessmentAi;
use App\Services\ProfileOptimization\Score\Assessment\ProfileAssessmentPresentation;
use App\Services\ProfileOptimization\Score\Assessment\ProfileObservationCollector;
use App\Services\ProfileOptimization\Score\Assessment\ReportConsistency;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ReportIntelligenceTest extends TestCase
{
    private const NOW = '2026-12-24T12:00:00+00:00';

    private function collect(array $facts, array $collected = []): array
    {
        return app(ProfileObservationCollector::class)->collect([...['category' => 'Plumber', 'name' => 'Acme'], ...$facts], [], $collected);
    }

    private function web(array $tel, string $text = 'Call us'): array
    {
        return ['web' => ['status' => 200, 'https' => true, 'viewport_meta' => true, 'overflow' => 0, 'small_text' => 0, 'menu' => true, 'links' => [], 'load_ms' => 900,
            'tel_links' => $tel, 'social' => [], 'forms' => 0, 'booking_links' => [], 'pages' => [['url' => 'https://acme.test/', 'title' => 'Acme', 'text' => $text]]]];
    }

    public function test_no_replies_never_produces_a_reply_quality_judgement(): void
    {
        $o = $this->collect([], ['reviews' => ['collected_at' => self::NOW, 'items' => [['reviews_count' => 2, 'items' => [['timestamp' => '2026-01-01 00:00:00 +00:00'], ['timestamp' => '2026-02-01 00:00:00 +00:00']]]]]]);
        $this->assertSame('unavailable', $o['reviews.reply_quality']['status']);

        $validated = app(ProfileAssessmentAi::class)->validate(['findings' => [['check_id' => 'reviews.reply_quality', 'state' => 'FAIL', 'evidence_refs' => ['reviews.r1'], 'explanation' => 'Unanswered.', 'confidence' => 'high']]],
            ['reviews.r1' => 'Review: bad | Owner reply: (none)'], ['reviews.reply_quality']);
        $this->assertSame('UNKNOWN', $validated['findings']['reviews.reply_quality']['state']);
    }

    public function test_a_different_website_number_is_a_question_and_a_tel_link_is_tappable(): void
    {
        $o = $this->collect(['phone' => '312-555-0100'], $this->web(['3125550199']));
        $this->assertSame('conflict', $o['phone.website_match']['status']);
        $this->assertTrue($o['phone.click_to_call']['value']);

        $o = $this->collect(['phone' => '312-555-0100'], $this->web(['3125550100', '3125550199']));
        $this->assertSame('PASS', $o['phone.website_match']['value']);
    }

    public function test_a_service_area_business_is_not_asked_to_publish_a_street_address(): void
    {
        $this->assertSame('not_applicable', $this->collect(['address' => 'Giddings, TX 78942'])['address.complete']['status']);
        $this->assertFalse($this->collect(['address' => 'Austin, TX', 'category' => 'Restaurant'])['address.complete']['value']);
    }

    private function growth(array $context, ?string $vertical = 'home_services'): array
    {
        $result = (new ProfileAssessment)->assess(['place_id' => 'p', 'vertical' => $vertical], [], self::NOW, 'public');
        $result['rows'] = (new ProfileAssessmentPresentation)->rows($result);

        return (new GrowthPriorities)->build($result, [...['name' => 'Acme', 'category' => 'Plumber', 'rating' => 4.8, 'reviews' => 200, 'visibility' => []], ...$context]);
    }

    public function test_priorities_and_headline_follow_evidence_and_not_the_score(): void
    {
        $search = fn (int $top3): array => ['keyword' => 'plumber', 'found' => 100, 'top3' => $top3, 'total' => 100];

        $weak = $this->growth(['visibility' => [$search(0), $search(1)]]);
        $this->assertSame('discovery', $weak['priorities'][0]['key']);
        $this->assertStringContainsString('customers rate you 4.8 stars', $weak['headline']);

        $trust = $this->growth(['rating' => 2.8, 'reviews' => 4, 'visibility' => [$search(90)], 'replies' => ['seen' => 0, 'due' => 4, 'inspected' => 4]]);
        $this->assertSame('reputation', $trust['priorities'][0]['key']);
        $this->assertStringContainsString('Customer trust', $trust['headline']);

        $strong = $this->growth(['visibility' => [$search(95)]]);
        $this->assertNotContains('Measured gap', array_column($strong['priorities'], 'type'));
        foreach ($strong['priorities'] as $priority) {
            foreach (['found', 'why', 'helps', 'greplio', 'confirm'] as $answer) {
                $this->assertNotEmpty($priority[$answer], "{$priority['key']} {$answer}");
            }
        }
    }

    /** @return array<string, array{string, string}> */
    public static function contradictions(): array
    {
        return [
            'replies' => ['replies_seen', 'Your replies are polite but generic.'],
            'phone' => ['tel_link_seen', 'Your website phone number cannot be tapped to call.'],
            'https' => ['https', 'Switch to HTTPS.'],
            'booking' => ['booking_seen', 'No clear way to contact or book was found.'],
            'products' => ['products_unknown', 'You have no products.'],
            'services' => ['services_unknown', 'No service list is published.'],
            'searches' => ['weak_searches', 'You show up well in all searches.'],
        ];
    }

    #[DataProvider('contradictions')]
    public function test_contradicting_wording_is_reported(string $fact, string $text): void
    {
        $facts = ['replies_seen' => false, 'tel_link_seen' => false, 'https' => false, 'booking_seen' => false, 'products_unknown' => false, 'services_unknown' => false, 'weak_searches' => 0];
        $facts[$fact] = match ($fact) {
            'replies_seen' => false, 'weak_searches' => 1, default => true,
        };
        $this->assertCount(1, (new ReportConsistency)->violations($facts, ['table' => $text]));
        $this->assertSame([], (new ReportConsistency)->violations($facts, ['table' => 'Confirm which number customers should use.']));
    }

    public function test_reviews_reporting_closure_come_before_any_growth_advice(): void
    {
        $o = $this->collect([], ['reviews' => ['collected_at' => self::NOW, 'items' => [['reviews_count' => 1, 'items' => [['timestamp' => '2024-09-13 00:00:00 +00:00', 'review_text' => 'Out of buisness, phone is disconnected']]]]]]);
        $this->assertTrue($o['integrity.closure']['concern']);

        $growth = $this->growth(['closure' => 'A public review says this business has closed.', 'visibility' => []]);
        $this->assertSame('open', $growth['priorities'][0]['key']);
        $this->assertStringContainsString('has closed', $growth['headline']);
    }

    public function test_an_encoded_space_is_not_read_as_digits_and_a_booking_link_is_an_enquiry_path(): void
    {
        $web = $this->web(['+312-555-0100%C2%A0']);
        $web['web']['booking_links'] = ['https://book.test/'];
        $o = $this->collect(['phone' => '312-555-0100'], $web);
        $this->assertSame('PASS', $o['phone.website_match']['value']);
        $this->assertSame('PASS', $o['website.enquiry_path']['value']);
    }

    public function test_a_product_search_outside_the_trade_is_not_made_a_priority(): void
    {
        $search = fn (string $keyword, int $top3): array => ['keyword' => $keyword, 'found' => $top3, 'top3' => $top3, 'total' => 100];
        $growth = $this->growth(['category' => 'Musical instrument store', 'visibility' => [$search('guitar tuner', 0), $search('music store near me', 100)]], 'retail');
        $this->assertNotContains('discovery', array_column($growth['priorities'], 'key'));
    }
}
