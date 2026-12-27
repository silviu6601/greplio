<?php

namespace Tests\Unit;

use App\Services\ProfileOptimization\Score\Assessment\GrowthPriorities;
use App\Services\ProfileOptimization\Score\Assessment\OperatingStatus;
use App\Services\ProfileOptimization\Score\Assessment\ProfileAssessment;
use App\Services\ProfileOptimization\Score\Assessment\ProfileAssessmentAi;
use App\Services\ProfileOptimization\Score\Assessment\ProfileAssessmentPresentation;
use App\Services\ProfileOptimization\Score\Assessment\ProfileObservationCollector;
use App\Services\ProfileOptimization\Score\Assessment\ReportConsistency;
use App\Services\ProfileOptimization\Score\Assessment\ReviewIntelligence;
use App\Services\ProfileOptimization\Score\Assessment\SearchRelevance;
use App\Services\ProfileOptimization\Score\Assessment\ServiceExtraction;
use App\Services\ProfileOptimization\Score\Assessment\WebsiteIdentity;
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
        $this->assertStringContainsString('Your customers rate you highly', $weak['headline']);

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

        $operating = (new OperatingStatus)->assess('open', [['timestamp' => '2024-09-13 00:00:00 +00:00', 'review_text' => 'Out of buisness, phone is disconnected']]);
        $this->assertSame(['unconfirmed_report', false], [$operating['state'], $operating['eligible']]);
        $this->assertStringContainsString('not confirmed', $operating['note']);

        $growth = $this->growth(['operating' => $operating, 'rating' => 2.8, 'reviews' => 4, 'replies' => ['seen' => 0, 'due' => 4, 'inspected' => 4],
            'visibility' => [['keyword' => 'plumber near me', 'found' => 100, 'top3' => 99, 'total' => 100]]]);
        $this->assertSame(['open', 'protect'], array_column($growth['priorities'], 'key'));
        $this->assertStringContainsString('still show your listing in the top three', $growth['headline']);
        $this->assertStringNotContainsString('closed', $growth['headline']);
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

    public function test_a_listing_marked_closed_is_not_eligible_for_outreach_and_an_open_one_is(): void
    {
        $this->assertFalse((new OperatingStatus)->assess('closed_forever', [])['eligible']);
        $this->assertTrue((new OperatingStatus)->assess('close', [['review_text' => 'We arrived after they closed for the night.']])['eligible']);
    }

    public function test_contact_rows_are_not_shown_as_verified_while_operating_status_is_unconfirmed(): void
    {
        $result = (new ProfileAssessment)->assess(['place_id' => 'p', 'vertical' => 'home_services'], $this->collect(['phone' => '312-555-0100'], $this->web(['3125550100'])), self::NOW, 'public');
        $rows = array_column((new ProfileAssessmentPresentation)->rows([...$result, 'operating' => ['eligible' => false]]), null, 'key');
        $this->assertSame(['Needs confirmation', null], [$rows['phone']['value'], $rows['phone']['display']]);
        $this->assertStringContainsString('Do not ask for new reviews', $rows['reviews']['action']);
    }

    public function test_another_branch_number_is_not_an_inconsistency_for_this_location(): void
    {
        $text = 'Call Us 24/7: Loop (312) 555-0100 River North (312) 555-0199';
        $this->assertSame(['3125550199' => 'River North'], (new WebsiteIdentity)->numbers([['text' => $text]], 'Acme Dental - Loop')['other_branch']);

        $o = $this->collect(['name' => 'Acme Dental - Loop', 'phone' => '312-555-0100'], $this->web(['3125550100', '3125550199'], $text));
        $this->assertSame('PASS', $o['phone.website_match']['value']);
        $this->assertSame('Your website shows the same phone number as your listing.', $o['phone.website_match']['note']);

        $o = $this->collect(['name' => 'Acme Dental - Loop', 'phone' => '773-555-0111'], $this->web(['3125550100', '3125550199'], $text));
        $this->assertStringContainsString('0100', $o['phone.website_match']['note']);
        $this->assertStringNotContainsString('0199', $o['phone.website_match']['note']);

        // Without a branch label nothing is excluded.
        $this->assertSame([], (new WebsiteIdentity)->numbers([['text' => $text]], 'Acme Dental')['other_branch']);
    }

    public function test_concrete_booking_obstacles_are_reported_only_when_observed(): void
    {
        $issues = (new WebsiteIdentity)->journeyIssues(['tel_links' => ['+312-555-0100%C2%A0'], 'load_ms' => 900, 'pages' => []]);
        $this->assertCount(1, $issues);
        $this->assertSame([], (new WebsiteIdentity)->journeyIssues(['tel_links' => ['+13125550100', '3125550100'], 'load_ms' => 900, 'pages' => [['text' => 'Rates from $99']]]));
    }

    public function test_search_relevance_separates_local_buying_intent_from_tools_and_information(): void
    {
        $judge = fn (string $keyword, array $offerings): array => (new SearchRelevance)->classify($keyword, $offerings);
        $music = ['Musical instrument store', 'Guitar store'];
        $this->assertSame(['informational', false], [$judge('guitar tuner', $music)['intent'], $judge('guitar tuner', $music)['commercial']]);
        $this->assertSame(['local', true], [$judge('guitar store near me', $music)['intent'], $judge('guitar store near me', $music)['commercial']]);
        $this->assertFalse($judge('handyman rates', ['Handyman'])['commercial']);
        $this->assertTrue($judge('boutique hotel river north', ['Hotel', 'River North'])['geographic']);
        $this->assertFalse($judge('dog grooming near me', $music)['commercial']);
    }

    public function test_themes_are_recurring_only_when_several_reviews_raise_them_and_allegations_are_kept_apart(): void
    {
        $review = fn (int $stars, string $text, ?string $reply = null, string $at = '2026-10-01'): array => ['rating' => ['value' => $stars], 'review_text' => $text, 'owner_answer' => $reply, 'timestamp' => "{$at} 00:00:00 +00:00"];
        $reviews = [$review(2, 'So loud at night', 'Sorry'), $review(1, 'Noisy and loud'), $review(2, 'The noise was awful'), $review(2, 'Rude at the desk'),
            $review(1, 'I think there were bed bugs in the room and nobody listened to us at all during the stay.'), $review(5, 'Friendly staff', null, '2026-12-23')];
        $result = (new ReviewIntelligence)->analyze($reviews, self::NOW);

        $this->assertSame([['noise', 3]], array_map(fn (array $t): array => [$t['theme'], $t['reviews']], $result['recurring']));
        $this->assertContains('staff attitude', array_column($result['isolated'], 'theme'));
        $this->assertSame(['pests'], array_column($result['sensitive'], 'theme'));
        $this->assertSame([1, 1, 4], [$result['replied'], $result['recent_waiting'], $result['overdue']]);
        $this->assertNull((new ReviewIntelligence)->replyCandidate([$reviews[4]]));
    }

    public function test_unanswered_recent_reviews_are_not_called_overdue_and_do_not_become_a_priority(): void
    {
        $o = $this->collect([], ['reviews' => ['collected_at' => self::NOW, 'items' => [['reviews_count' => 900, 'items' => [['timestamp' => '2026-12-22 00:00:00 +00:00']]]]]]);
        $this->assertStringContainsString('none is overdue', $o['reviews.reply_coverage']['note']);

        $growth = $this->growth(['category' => 'Barbecue restaurant', 'replies' => ['seen' => 0, 'due' => 0, 'inspected' => 50],
            'visibility' => [['keyword' => 'barbecue restaurant near me', 'found' => 100, 'top3' => 100, 'total' => 100]]], 'restaurant');
        $this->assertNotContains('reputation', array_column($growth['priorities'], 'key'));
        $this->assertStringContainsString('the one relevant search', $growth['headline']);
        $this->assertStringNotContainsString('Acme', $growth['headline']);
    }

    public function test_services_named_on_a_retailer_website_are_suggestions(): void
    {
        $found = (new ServiceExtraction)->fromWebsite([['url' => 'https://shop.test/', 'text' => 'Sell and Trade Shipping Repairs']], 'retail');
        $this->assertSame(['Instrument repairs', 'Buying and trade-ins', 'Shipping'], array_column($found, 'name'));
        $this->assertContains('TV mounting', array_column((new ServiceExtraction)->fromWebsite([['text' => 'From mounting your TV to tiling your bathroom']], 'home_services'), 'name'));
    }

    public function test_a_draft_may_not_invent_an_offer_or_accept_an_allegation(): void
    {
        $validated = app(ProfileAssessmentAi::class)->validate(['items' => [
            ['title' => 'Post: Visit', 'text' => 'Ask about our free consultation.', 'evidence_refs' => ['website.p1']],
            ['title' => 'Reply: Sorry', 'text' => 'We have fixed the problem you saw.', 'evidence_refs' => ['website.p1']],
            ['title' => 'Post: Repairs', 'text' => 'We repair guitars. Stop by the showroom.', 'evidence_refs' => ['website.p1']],
        ]], ['website.p1' => 'Repairs'], []);
        $this->assertSame(['Post: Repairs'], array_column($validated['items'], 'title'));
    }

    public function test_an_ordinary_mention_of_an_appointment_or_good_service_is_not_a_complaint(): void
    {
        $review = fn (string $text): array => ['rating' => ['value' => 2], 'review_text' => $text, 'timestamp' => '2026-10-01 00:00:00 +00:00'];
        $result = (new ReviewIntelligence)->analyze([$review('She was sniffling the whole appointment.'), $review('Great customer service but the parking is hard.'),
            $review('They scheduled me for a cleaning without a hygienist.'), $review('My appointment was lost.'), $review('They cancelled on me twice.')], self::NOW);
        $this->assertSame([['booking and scheduling', 3]], array_map(fn (array $t): array => [$t['theme'], $t['reviews']], $result['recurring']));
        $this->assertNotContains('staff attitude', array_column($result['isolated'], 'theme'));
    }

    public function test_one_reply_is_too_few_to_judge_reply_quality(): void
    {
        $o = $this->collect([], ['reviews' => ['collected_at' => self::NOW, 'items' => [['reviews_count' => 2, 'items' => [
            ['timestamp' => '2026-10-01 00:00:00 +00:00', 'owner_answer' => 'Thanks'], ['timestamp' => '2026-09-01 00:00:00 +00:00']]]]]]);
        $this->assertSame('unavailable', $o['reviews.reply_quality']['status']);
    }

    public function test_the_photo_action_names_what_that_kind_of_business_should_show(): void
    {
        $result = (new ProfileAssessment)->assess(['place_id' => 'p', 'vertical' => 'restaurant'], [], self::NOW, 'public');
        $rows = array_column((new ProfileAssessmentPresentation)->rows($result), null, 'key');
        $this->assertStringContainsString('your food', $rows['photos']['action']);
        $this->assertStringNotContainsString('restricted', (new ProfileAssessmentPresentation)->rows((new ProfileAssessment)->assess(['place_id' => 'p', 'vertical' => 'hotel'], [], self::NOW, 'public'))[17]['found']);
    }

    public function test_duplicate_services_missing_days_and_unsupported_description_claims_are_caught(): void
    {
        $o = $this->collect(['services' => ['Plumbing Repair Work', 'Any Plumbing Repairs', 'Toilet repair']]);
        $this->assertFalse($o['services.no_duplicates']['value']);
        $this->assertTrue($this->collect(['services' => ['Toilet repair', 'Water heater repair']])['services.no_duplicates']['value']);

        $days = ['monday' => [1], 'tuesday' => [1], 'wednesday' => [1], 'thursday' => [1], 'friday' => null, 'saturday' => null, 'sunday' => [1]];
        $o = $this->collect(['work_hours' => $days], $this->web([], 'We are open 7 days a week'));
        $this->assertSame('conflict', $o['hours.all_days']['status']);

        $this->assertSame(['a spa', 'Italian food'], (new WebsiteIdentity)->descriptionConflicts('A spa and an Italian restaurant', [['text' => 'Mediterranean dining']]));
        $this->assertSame('partial', $this->collect([], $this->web(['+312-555-0100']))['phone.click_to_call']['value']);
    }

    public function test_praise_is_not_answered_like_a_complaint(): void
    {
        $output = ['items' => [['title' => 'Reply: Thanks', 'text' => 'Please contact us to discuss your visit.', 'evidence_refs' => ['target.review']]]];
        $this->assertSame([], app(ProfileAssessmentAi::class)->validate($output, ['target.review' => '5 stars: Great'], [])['items']);
        $this->assertCount(1, app(ProfileAssessmentAi::class)->validate($output, ['target.review' => '2 stars: Loud'], [])['items']);
    }

    public function test_a_faulty_call_link_is_not_reported_as_a_missing_one(): void
    {
        $result = (new ProfileAssessment)->assess(['place_id' => 'p', 'vertical' => 'retail'], $this->collect(['phone' => '312-555-0100'], $this->web(['+312-555-0100'])), self::NOW, 'public');
        $phone = array_column((new ProfileAssessmentPresentation)->rows($result), null, 'key')['phone'];
        $this->assertStringContainsString('without the US code', $phone['found']);
        $this->assertStringNotContainsString('No tap-to-call', $phone['found']);
    }

    public function test_the_same_street_written_differently_is_the_same_address(): void
    {
        $site = new WebsiteIdentity;
        $this->assertTrue($site->showsStreet('25 E Washington St Ste 1921, Chicago, IL 60602', [['text' => '25 East Washington Street #1921']]));
        $this->assertTrue($site->showsStreet('127 W Huron St, Chicago, IL 60654', [['text' => '127 West Huron at LaSalle']]));
        $this->assertFalse($site->showsStreet('158 W 72nd St, New York, NY', [['text' => '254 West 98th Street, New York']]));
        $this->assertSame('254 West 98th Street', $site->otherStreet('158 W 72nd St, New York, NY', [['text' => 'Visit 254 West 98th Street, New York']]));
    }

    public function test_closed_days_count_as_stated_hours(): void
    {
        $open = [['open' => ['hour' => 8, 'minute' => 0], 'close' => ['hour' => 17, 'minute' => 0]]];
        $week = ['monday' => $open, 'tuesday' => $open, 'wednesday' => $open, 'thursday' => $open, 'friday' => $open, 'saturday' => null, 'sunday' => null];
        $this->assertSame('PASS', $this->collect(['work_hours' => $week])['hours.all_days']['value']);
        unset($week['sunday']);
        $this->assertSame('PARTIAL', $this->collect(['work_hours' => $week])['hours.all_days']['value']);
    }

    public function test_a_description_draft_holds_no_research_notes(): void
    {
        $draft = 'Acme is a music store in Chicago. Staff are described as musicians, and the business says it has served players for 30 years. The website states that members get a plan. Visit the showroom. Please confirm details with the office.';
        $this->assertSame('Acme is a music store in Chicago. Visit the showroom.', app(ProfileAssessmentAi::class)->publishable($draft));
    }

    public function test_a_disputed_claim_and_a_service_stuffed_name_are_named(): void
    {
        $present = new ProfileAssessmentPresentation;
        $this->assertSame('“spa” is not supported by what we could see.', $present->claim('No prohibited content is apparent, but “spa” is not supported by the supplied website snippet.'));

        $facts = ['description.compliant_content' => ['status' => 'observed', 'scope' => 'AI_DERIVED_FROM_VERIFIED_EVIDENCE', 'source' => 'ai', 'value' => 'FAIL'], 'identity.no_keywords' => ['status' => 'observed', 'scope' => 'PUBLIC_PROVIDER', 'value' => false]];
        $result = (new ProfileAssessment)->assess(['place_id' => 'p', 'vertical' => 'dental_health'], $facts, self::NOW, 'public');
        $result['listing_name'] = 'Plumber Painter | Acme';
        $result['rows'] = $present->rows($result);
        $rows = array_column($result['rows'], null, 'key');
        $this->assertStringContainsString('Plumber Painter | Acme', $rows['identity']['found']);
        $this->assertStringContainsString('a claim you should be able to back up', $rows['description']['found']);
        $this->assertSame('Check that you can back up “We accept ALL PPO plans” in your description.', $present->backUp('No issue is observed. However, "We accept ALL PPO plans" is not supported, so this is not reported.'));

        $growth = (new GrowthPriorities)->build($result, ['name' => 'Acme', 'listing_name' => 'Plumber Painter | Acme', 'category' => 'Dentist', 'rating' => 4.8, 'reviews' => 200, 'visibility' => []]);
        $this->assertSame(['statement', 'listing_name'], array_slice(array_column($growth['priorities'], 'key'), 0, 2));
    }

    public function test_each_kind_of_business_gets_its_own_goal(): void
    {
        $result = ['rows' => [['key' => 'services', 'status' => 'not_applicable', 'found' => '']], 'records' => [], 'business' => ['vertical' => 'hotel'], 'overall' => ['display' => 85]];
        $goal = fn (int $top3, array $context = []): string => (new GrowthPriorities)->build($result, ['name' => 'Acme', 'category' => 'Hotel', 'rating' => 4.8, 'reviews' => 900,
            'visibility' => [['keyword' => 'hotel near me', 'found' => 100, 'top3' => $top3, 'total' => 100]], ...$context])['strategy']['goal'];

        $this->assertSame('Turn more searches into reservations', $goal(0));
        $this->assertSame('Protect your success and add new business', $goal(98));
        $this->assertSame('Turn visibility into trust and contact', $goal(98, ['reviews' => 3]));
        $this->assertSame('First confirm you are open', $goal(98, ['operating' => ['eligible' => false, 'note' => 'Reported closed.', 'state' => 'reported']]));
    }
}
