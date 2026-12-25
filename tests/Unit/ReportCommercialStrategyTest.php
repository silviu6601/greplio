<?php

namespace Tests\Unit;

use App\Services\ProfileOptimization\Score\Assessment\ProfileAssessmentAi;
use App\Services\ProfileOptimization\Score\Assessment\RelatedListings;
use App\Services\ProfileOptimization\Score\Assessment\ReviewIntelligence;
use App\Services\ProfileOptimization\Score\Assessment\SearchDemand;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class ReportCommercialStrategyTest extends TestCase
{
    public function test_owner_entered_offers_and_statements_are_not_services(): void
    {
        $names = [
            'Gutter cleaning' => true, 'Free-standing bathtub installation' => true, 'Gluten free catering' => true, 'Buyback and consignment' => true, 'TV mounting' => true, 'Off-road tire repair' => true,
            'Buy one get one free' => false, 'BOGO oil change' => false, '2 for 1 cleaning' => false, 'Half price drains' => false, 'Gutter repair 50% off' => false, 'Free estimates' => false,
            'Best plumber in town' => false, 'Your trusted experts' => false, 'We fix everything' => false, 'Call now' => false, 'Text me 212-555-1212' => false, 'visit example.com' => false,
        ];
        foreach (['Real estate deals', 'Deal closing services', 'Discount tire installation', 'Coupon printing', 'Special needs tutoring', 'Special effects makeup', 'Affordable housing consulting', 'Great room remodeling',
            'Great Dane grooming', 'Leading edge repair', 'Mr. Handyman repairs', 'Dr. visits', 'US passport photos', 'I-9 verification', '2 off-road tires', 'Septic tanks 1000 1500 gallon', 'Interest free financing', 'Allergen free catering'] as $name) {
            $names[$name] = true;
        }
        foreach (['Two for one', 'Ten percent off', 'Save 20 percent', '99 dollars drain cleaning', 'only 49 USD', 'Sale', 'Clearance sale', 'Lowest prices in NYC', 'Holiday savings', 'Call Vlad today', 'Act now', 'nine one seven two one four',
            '1-800-FLOWERS', 'email vlad at gmail dot com', 'vladfix dot nyc', 'vladfix.ai', 'Just do it', 'No job too small', 'Licensed and insured', 'Award winning', 'World class', 'Number 1 plumber', 'Five star service', 'test', 'none', '123 Main Street'] as $name) {
            $names[$name] = false;
        }
        foreach (['Snow clearance', 'Land clearance', 'Site clearance', 'Event promotion', 'Savings account setup', 'U.S. tax filing'] as $name) {
            $names[$name] = true;
        }
        foreach (['Open 24 hours', 'Open now', 'Big sale', 'Save big today', 'Low prices', 'Limited offer', 'Price match', 'No hidden fees', 'Freebies', 'Gratis estimate', 'Quality work', 'Premier provider', 'Fast and reliable service',
            'Family owned since 1990', 'Walk-ins welcome', 'Refer a friend', 'from 49', 'vladfix.app', 'vladfix.shop', 'yes'] as $name) {
            $names[$name] = false;
        }
        foreach (['Senior discount', 'Military discount', 'Discount for seniors', 'Seniors discount', 'Holiday specials', 'Spring special', 'Summer sale', 'Black Friday sale', 'Weekly deals', 'Daily deals', 'Winter sale on now', 'Sale this week',
            'Coupon inside', 'Mention this ad', 'No extra charge'] as $name) {
            $names[$name] = false;
        }
        $script = 'const ok=require("./scripts/report-service-name.cjs");process.stdout.write(JSON.stringify(JSON.parse(process.argv[1]).map(ok)));';
        $process = new Process(['node', '-e', $script, json_encode(array_keys($names))], base_path());
        $process->mustRun();

        $this->assertSame(array_combine(array_keys($names), array_values($names)), array_combine(array_keys($names), json_decode($process->getOutput(), true)));
    }

    public function test_a_small_or_short_review_sample_is_not_read_as_no_problem(): void
    {
        $reviews = new ReviewIntelligence;
        $sample = fn (int $count, string $from): array => ['inspected' => $count, 'from' => $from, 'to' => 'December 24, 2026'];

        $this->assertStringContainsString('Only 4 reviews', $reviews->sampleLimit($sample(4, 'January 1, 2020')));
        $this->assertStringContainsString('only 4 days', $reviews->sampleLimit($sample(50, 'December 20, 2026')));
        $this->assertNull($reviews->sampleLimit($sample(50, 'September 1, 2026')));
        $this->assertNull($reviews->sampleLimit(['inspected' => 0]));
    }

    public function test_only_businesses_doing_the_same_work_are_direct_competitors(): void
    {
        $listings = new RelatedListings;

        $this->assertTrue($listings->isDirectCompetitor('Hotel', ['Hotel']));
        $this->assertFalse($listings->isDirectCompetitor('Lounge bar', ['Hotel'], 'restaurant', 'hotel'));
        $this->assertTrue($listings->isDirectCompetitor('Dental implants provider', ['Dental clinic'], 'dental_health', 'dental_health'));
        $this->assertFalse($listings->isDirectCompetitor('Home cinema installation', ['Handyman'], 'home_services', 'home_services'));
        $this->assertFalse($listings->isDirectCompetitor(null, ['Hotel']));
    }

    public function test_an_advertised_service_is_awaiting_confirmation_rather_than_irrelevant(): void
    {
        $rows = (new SearchDemand)->rows(
            [['keyword' => 'mechanical repairs near me', 'search_volume' => 10], ['keyword' => 'dental clinic near me', 'search_volume' => 1600], ['keyword' => 'guitar tuner', 'search_volume' => 3600]],
            ['rejected_candidates' => [['keyword' => 'mechanical repairs near me'], ['keyword' => 'dental clinic near me'], ['keyword' => 'guitar tuner']]],
            [], ['Handyman'], ['Mechanical repairs'], 'Dental clinic',
        );
        $groups = array_column($rows, 'group', 'keyword');

        $this->assertSame('confirm', $groups['mechanical repairs near me']);
        $this->assertSame('customer', $groups['dental clinic near me']);
        $this->assertSame('excluded', $groups['guitar tuner']);
    }

    public function test_a_finding_does_not_explain_how_it_was_judged(): void
    {
        $plain = fn (string $text): string => app(ProfileAssessmentAi::class)->plain($text);

        $this->assertSame('The page names both services.', $plain('The page names both services. A website is not expected to contain the words near me.'));
        $this->assertSame('The category matches the search.', $plain("The category matches the search; 'near me' is not treated as a required content term."));
        $this->assertSame('The page lists repairs.', $plain('The page lists repairs. This describes content coverage only and makes no claim about rankings or demand.'));
        $this->assertSame('Rates near the station are listed.', $plain('Rates near the station are listed.'));
    }

    public function test_a_limit_of_the_check_is_not_scored_against_the_business(): void
    {
        $ai = app(ProfileAssessmentAi::class);
        $finding = ['state' => 'PARTIAL', 'explanation' => 'A booking button is shown. Page text was read, which does not verify the booking flow.'];

        $this->assertSame('UNKNOWN', $ai->settle('booking.clear_journey', $finding, 'hotel')['state']);
        $urgency = ['state' => 'PARTIAL', 'explanation' => 'Repair and installation are not distinguished.'];
        $this->assertSame('UNKNOWN', $ai->settle('keywords.intent_distinction', $urgency, 'retail')['state']);
        $this->assertSame('PARTIAL', $ai->settle('keywords.intent_distinction', $urgency, null)['state']);
        $pictures = ['state' => 'PARTIAL', 'explanation' => 'Posts are useful. No post image evidence is supplied, so useful pictures cannot be confirmed.'];
        $this->assertSame('UNKNOWN', $ai->settle('posts.useful', $pictures, 'retail')['state']);
        $routes = $ai->settle('booking.clear_journey', ['state' => 'PARTIAL', 'explanation' => 'Several routes are shown without a primary path or a confirmed online-booking completion flow.'], 'dental_health');
        $this->assertSame(['PARTIAL', 'Several routes are shown without a primary path.'], [$routes['state'], $routes['explanation']]);
    }
}
