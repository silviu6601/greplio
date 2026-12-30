<?php

namespace Tests\Unit;

use App\Services\AiBrain\AiProviderRouter;
use App\Services\ProfileOptimization\Score\ProfilePhotoAssessor;
use App\Services\ProfileOptimization\Score\ProfileScoreAiAssessor;
use App\Services\ProfileOptimization\Score\ProfileScoreEngine;
use App\Services\ProfileOptimization\Score\ProfileScoreEvidence;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Every business below is a synthetic FIXTURE, not an audit of a real business. */
class ProfileOptimizationScoreTest extends TestCase
{
    private function engine(): ProfileScoreEngine
    {
        return new ProfileScoreEngine;
    }

    /** @return array<string, array<string, mixed>> */
    private function all(string $state): array
    {
        $results = [];
        foreach (config('profile_score.categories') as $category => $definition) {
            foreach (array_keys($definition['checks']) as $check) {
                $results["{$category}.{$check}"] = ['state' => $state];
            }
        }

        return $results;
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function facts(array $overrides = []): array
    {
        $day = [['open' => ['hour' => 9, 'minute' => 0], 'close' => ['hour' => 17, 'minute' => 0]]];
        $peers = array_map(fn (int $i): array => ['name' => "Peer {$i}", 'place_id' => "p{$i}", 'ownership' => 'independent', 'category' => 'Plumber', 'review_count' => 40, 'relevance_confidence' => 0.9, 'latitude' => 40.0, 'longitude' => -73.0], range(1, 5));

        return [...[
            'report_id' => 'fixture', 'listing_id' => 'fixture-place', 'mode' => 'public', 'observed_at' => '2026-12-01', 'name' => 'Fixture Plumbing', 'category' => 'Plumber',
            'phone' => '+1 212-555-0101', 'website' => 'https://fixture.example', 'address' => '1 Fixture St', 'latitude' => 40.0, 'longitude' => -73.0,
            'work_hours' => array_fill_keys(['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'], $day), 'description' => 'Fixture plumber.',
            'services' => null, 'additional_categories' => null, 'posts' => null, 'photo_count' => 8, 'rating' => 4.8, 'review_count' => 40,
            'reviews' => [['date' => '2026-11-20', 'has_owner_reply' => true]], 'competitors' => $peers,
            'website_pages' => [['url' => 'https://fixture.example', 'title' => 'Fixture', 'text' => 'Call 212-555-0101']],
            'keywords' => ['plumber near me'], 'service_area_business' => null, 'confirmed_offerings' => null, 'related_listings' => [],
        ], ...$overrides];
    }

    /** @return array<string, array<string, mixed>> */
    private function evaluate(array $overrides = []): array
    {
        return app(ProfileScoreEvidence::class)->results($this->facts($overrides));
    }

    public function test_weights_total_one_hundred(): void
    {
        $this->assertEquals(100, array_sum(array_column(config('profile_score.categories'), 'weight')));

        foreach (config('profile_score.categories') as $key => $category) {
            $this->assertEquals(100, array_sum(array_column($category['checks'], 'weight')), $key);
        }
    }

    public function test_fully_optimized_and_fully_failed_fixtures(): void
    {
        $best = $this->engine()->score($this->all('PASS'));
        $this->assertSame(100, $best['overall']['display']);
        $this->assertSame(100.0, $best['overall']['coverage']);
        $this->assertSame(0, $this->engine()->score($this->all('FAIL'))['overall']['display']);
        $this->assertSame(50, $this->engine()->score($this->all('PARTIAL'))['overall']['display']);
    }

    public function test_unknown_reduces_coverage_not_score_and_suppresses_weak_results(): void
    {
        $results = $this->all('PASS');
        foreach (array_keys(config('profile_score.categories.services.checks')) as $check) {
            $results["services.{$check}"] = ['state' => 'UNKNOWN'];
        }
        $score = $this->engine()->score($results);
        $this->assertSame(100, $score['overall']['display']);
        $this->assertEqualsWithDelta(88.0, $score['overall']['coverage'], 0.0001);
        $this->assertNull($score['categories']['services']['score']);

        foreach (array_keys(config('profile_score.categories.contact.checks')) as $check) {
            $results["contact.{$check}"] = ['state' => 'UNKNOWN'];
        }
        $strict = new ProfileScoreEngine([...config('profile_score'), 'overall_coverage_minimum' => 80.0]);
        $this->assertSame('preliminary', $strict->score($results)['overall']['status']);
        $this->assertSame(100, $this->engine()->score($results)['overall']['display']);
        $this->assertEqualsWithDelta(73.0, $this->engine()->score($results)['overall']['coverage'], 0.0001);
    }

    public function test_not_applicable_is_removed_from_the_calculation(): void
    {
        $results = $this->all('PASS');
        foreach (array_keys(config('profile_score.categories.services.checks')) as $check) {
            $results["services.{$check}"] = ['state' => 'NOT_APPLICABLE'];
        }
        $score = $this->engine()->score($results);
        $this->assertSame(88.0, $score['overall']['applicable_weight']);
        $this->assertSame(100.0, $score['overall']['coverage']);
    }

    public function test_nothing_assessed_and_unidentified_listing_give_no_score(): void
    {
        foreach (['UNKNOWN', 'NOT_APPLICABLE'] as $state) {
            $score = $this->engine()->score($this->all($state));
            $this->assertNull($score['overall']['score']);
            $this->assertNull($score['overall']['provisional_internal']);
            $this->assertTrue(is_finite($score['overall']['coverage']));
        }
        $this->assertNull($this->engine()->score($this->all('PASS'), false)['overall']['score']);
    }

    #[DataProvider('boundaries')]
    public function test_band_boundaries(float $score, string $band): void
    {
        $this->assertSame($band, $this->engine()->band($score)['key']);
    }

    /** @return array<int, array{float, string}> */
    public static function boundaries(): array
    {
        return [[0, 'attention'], [59, 'attention'], [59.49, 'attention'], [59.5, 'needs_improvement'], [60, 'needs_improvement'], [69, 'needs_improvement'], [69.49, 'needs_improvement'], [69.5, 'fair'], [70, 'fair'], [79, 'fair'], [79.49, 'fair'], [79.5, 'good'], [80, 'good'], [89, 'good'], [89.49, 'good'], [89.5, 'excellent'], [90, 'excellent'], [100, 'excellent']];
    }

    public function test_unrounded_values_are_used_and_results_reproduce(): void
    {
        $results = $this->evaluate();
        $first = $this->engine()->score($results);
        $this->assertSame($first, $this->engine()->score($results));
        $earned = 0.0;
        foreach ($first['categories'] as $category) {
            $applicable = array_sum(array_column($category['checks'], 'weight'));
            $earned += $category['weight'] * array_sum(array_column($category['checks'], 'earned_points')) / $applicable;
        }
        $this->assertEqualsWithDelta($earned, $first['overall']['earned_points'], 0.0001);
    }

    public function test_insufficient_public_data_and_unknown_services_posts_and_photos(): void
    {
        $results = $this->evaluate();
        $this->assertSame('UNKNOWN', $results['services.exists']['state']);
        $this->assertSame('UNKNOWN', $results['posts.recency']['state']);
        $this->assertSame('UNKNOWN', $results['photos.quality']['state']);
        $this->assertSame('UNKNOWN', $results['actions.attributes']['state']);
        $this->assertArrayNotHasKey('actions.booking', $results);
        $score = $this->engine()->score($results);
        $this->assertLessThan(80, $score['overall']['coverage']);
        $this->assertNotNull($score['overall']['score']);
    }

    public function test_verified_missing_information_on_a_connected_fixture(): void
    {
        $results = $this->evaluate(['mode' => 'connected', 'services' => [], 'posts' => [], 'description' => '', 'photo_count' => 0]);

        foreach (['services.exists', 'posts.recency', 'description.exists', 'photos.quantity'] as $check) {
            $this->assertSame('FAIL', $results[$check]['state'], $check);
        }
    }

    public function test_service_area_business_with_hidden_address_is_not_penalized(): void
    {
        $this->assertSame('PASS', $this->evaluate(['address' => null, 'service_area_business' => true, 'address_hidden' => true])['contact.address_suitability']['state']);
    }

    public function test_categories_single_correct_and_irrelevant_additional(): void
    {
        $this->assertSame('PASS', $this->evaluate(['additional_categories' => []])['categories.no_irrelevant']['state']);
        $this->assertSame('UNKNOWN', $this->evaluate(['additional_categories' => ['Florist']])['categories.no_irrelevant']['state']);
        $results = $this->all('PASS');
        $results['categories.no_irrelevant'] = ['state' => 'FAIL'];
        $this->assertSame(90, $this->engine()->score($results)['categories']['categories']['display']);
    }

    public function test_confirmed_service_coverage_is_continuous_and_ignores_duplicates(): void
    {
        $results = $this->evaluate(['mode' => 'connected', 'services' => ['Drain cleaning', 'drain cleaning', 'Toilet repair'], 'confirmed_offerings' => ['core' => ['Drain cleaning', 'Toilet repair', 'Water heaters', 'Faucets']]]);
        $this->assertSame(0.5, $results['services.core_coverage']['ratio']);
        $this->assertSame('PARTIAL', $results['services.core_coverage']['state']);
    }

    public function test_high_rating_few_reviews_and_many_reviews_weak_replies(): void
    {
        $few = $this->evaluate(['rating' => 5.0, 'review_count' => 1]);
        $many = $this->evaluate(['rating' => 4.9, 'review_count' => 400, 'reviews' => array_fill(0, 4, ['date' => '2026-11-01', 'has_owner_reply' => false])]);
        $this->assertLessThan($many['reviews.rating']['ratio'], $few['reviews.rating']['ratio']);
        $this->assertSame(1 / 40, $few['reviews.count']['ratio']);
        $this->assertSame('FAIL', $many['reviews.response_coverage']['state']);
        $this->assertSame('sample', $many['reviews.response_coverage']['scope']);
        $this->assertSame('UNKNOWN', $this->evaluate(['competitors' => []])['reviews.count']['state']);
    }

    public function test_conflicting_contacts_nearby_businesses_and_uncertain_duplicates(): void
    {
        $evidence = app(ProfileScoreEvidence::class);
        $facts = $this->facts(['phone' => '+1 917-555-0000', 'related_listings' => [['address' => '2 Other St']]]);
        $results = $evidence->results($facts);
        $this->assertSame('FAIL', $results['contact.consistency']['state']);
        $this->assertSame('UNKNOWN', $results['contact.identity']['state']);
        $this->assertSame(['contact_conflict', 'unresolved_listing'], array_column($evidence->flags($facts, $results), 'key'));

        $nearby = $this->facts();
        $nearby['competitors'][0]['ownership'] = 'uncertain';
        $nearby['competitors'][1]['place_id'] = 'fixture-place';
        $this->assertCount(3, $evidence->competitors($nearby));
    }

    public function test_priorities_put_integrity_first_then_value_not_lowest_percentage(): void
    {
        $results = $this->all('PASS');
        $results['contact.consistency'] = ['state' => 'FAIL'];
        foreach (array_keys(config('profile_score.categories.actions.checks')) as $check) {
            $results["actions.{$check}"] = ['state' => 'FAIL'];
        }
        $priorities = $this->engine()->priorities($this->engine()->score($results), [['key' => 'contact_conflict', 'detail' => 'Differ.']]);
        $this->assertSame(['contact_conflict', 'contact', 'actions'], array_column($priorities, 'category'));
    }

    public function test_booking_applies_only_to_businesses_that_need_it(): void
    {
        $this->assertSame('PASS', $this->evaluate()['actions.action_available']['state']);
        $this->assertSame('UNKNOWN', $this->evaluate(['category' => 'Dentist'])['actions.action_available']['state']);
        $this->assertSame('PARTIAL', $this->evaluate(['category' => 'Dentist', 'mode' => 'connected', 'book_online_url' => ''])['actions.action_available']['state']);
        $this->assertSame('PASS', $this->evaluate(['category' => 'Dentist', 'book_online_url' => 'https://fixture.example/book'])['actions.action_available']['state']);
        $this->assertSame('NOT_APPLICABLE', $this->evaluate(['category' => 'Park'])['hours.regular']['state']);
    }

    public function test_prepared_drafts_use_the_real_name_and_suit_the_business(): void
    {
        $prepared = app(ProfileScoreEvidence::class)->prepared($this->facts(['name' => 'Repairs & Painting | Fixture Co', 'category' => 'Restaurant']));
        $this->assertStringContainsString('choosing Fixture Co.', $prepared['review_request']);
        $this->assertContains('Real dishes as served', $prepared['photo_checklist']);
    }

    public function test_audit_research_never_changes_a_score(): void
    {
        $this->assertArrayNotHasKey('intents_identified', config('profile_score.categories.keywords.checks'));
        $few = $this->engine()->score($this->evaluate(['keywords' => []]));
        $this->assertSame($few, $this->engine()->score($this->evaluate(['keywords' => array_fill(0, 50, 'plumber near me')])));
    }

    public function test_unconfirmed_offerings_stay_unknown_even_if_ai_scored_them(): void
    {
        $evidence = app(ProfileScoreEvidence::class);
        $results = $evidence->requireConfirmation($this->all('PARTIAL'), $this->facts());
        foreach (config('profile_score.requires_confirmed_offerings') as $id) {
            $this->assertSame('UNKNOWN', $results[$id]['state']);
        }
        $confirmed = $evidence->requireConfirmation($this->all('PASS'), $this->facts(['confirmed_offerings' => ['core' => ['Drains']]]));
        $this->assertSame('PASS', $confirmed['description.offerings']['state']);
    }

    public function test_incomplete_high_scores_are_never_excellent(): void
    {
        $this->assertSame('good_so_far', $this->engine()->band(100, 70)['key']);
        $this->assertSame('good_so_far', $this->engine()->band(79.5, 99.9)['key']);
        $this->assertSame('fair', $this->engine()->band(79.49, 70)['key']);
        $this->assertSame('excellent', $this->engine()->band(100, 100)['key']);
    }

    public function test_low_coverage_is_preliminary_and_no_evidence_gives_no_score(): void
    {
        $results = $this->all('UNKNOWN');
        $results['reviews.count'] = ['state' => 'PASS'];
        $score = $this->engine()->score($results);
        $this->assertSame('preliminary', $score['overall']['status']);
        $this->assertSame(100, $score['overall']['display']);
        $this->assertSame('good_so_far', $score['overall']['band']['key']);
        $this->assertSame('insufficient_evidence', $this->engine()->score($this->all('UNKNOWN'))['overall']['status']);
    }

    public function test_possible_duplicates_are_excluded_from_the_benchmark(): void
    {
        $facts = $this->facts(['related_listings' => [['address' => '2 Other St']]]);
        $facts['competitors'][0]['website'] = 'https://www.fixture.example/about';
        $facts['competitors'][1]['address'] = '2 Other St.';
        $facts['competitors'][2]['website'] = $facts['competitors'][3]['website'] = 'https://same.example';
        $this->assertSame(['Peer 3', 'Peer 5'], array_column(app(ProfileScoreEvidence::class)->competitors($facts), 'name'));
    }

    public function test_new_business_and_business_without_website(): void
    {
        $new = $this->evaluate(['review_count' => 0, 'rating' => null, 'reviews' => []]);
        $this->assertSame('NOT_APPLICABLE', $new['reviews.recency']['state']);
        $this->assertSame('NOT_APPLICABLE', $new['reviews.response_coverage']['state']);
        $none = $this->evaluate(['website' => null, 'website_pages' => []]);
        $this->assertSame('UNKNOWN', $none['contact.destination']['state']);
        $this->assertSame('UNKNOWN', $none['contact.consistency']['state']);
    }

    public function test_opportunities_follow_each_business_evidence(): void
    {
        $evidence = app(ProfileScoreEvidence::class);
        $keys = function (array $overrides) use ($evidence): array {
            $facts = $this->facts($overrides);
            $results = $evidence->results($facts);

            return array_column($evidence->opportunities($facts, $results, $this->engine()->score($results)), 'key');
        };
        $this->assertSame([], $keys([]));
        $this->assertSame(['photos'], $keys(['photo_count' => 0]));
        $this->assertSame(['trust', 'reach', 'services'], $keys(['review_count' => 1, 'phone' => '+1 917-555-0000', 'advertised_services' => ['drain cleaning']]));
    }

    public function test_services_and_products_apply_by_business_type(): void
    {
        $offers = fn (string $category): array => array_map(fn (string $kind): ?bool => app(ProfileScoreEvidence::class)->offers(['category' => $category], $kind), ['services', 'products']);
        $this->assertSame([true, false], $offers('Handyman/Handywoman/Handyperson'));
        $this->assertSame([true, false], $offers('Dental clinic'));
        $this->assertSame([false, true], $offers('Shoe store'));
        $this->assertSame([true, true], $offers('Beauty salon'));
        $this->assertSame([true, false], $offers('Auto repair shop'));
        $this->assertSame([null, false], $offers('Coffee shop'));
        $this->assertSame([null, false], $offers('Italian restaurant'));
        $this->assertSame([null, null], $offers('Something unusual'));

        $handyman = $this->engine()->score($this->evaluate(['category' => 'Handyman']));
        $this->assertSame('not_applicable', $handyman['categories']['products']['status']);
        $this->assertEquals(97, $handyman['overall']['applicable_weight']);
        $shop = $this->evaluate(['category' => 'Shoe store', 'products' => [['name' => 'Boot', 'description' => 'Leather', 'image' => 'x'], ['name' => 'Shoe']]]);
        $this->assertSame('NOT_APPLICABLE', $shop['services.exists']['state']);
        $this->assertSame('PASS', $shop['products.exists']['state']);
        $this->assertSame(0.5, $shop['products.images']['ratio']);
        $this->assertSame('UNKNOWN', $shop['products.pricing_availability']['state']);
        $this->assertSame('UNKNOWN', $this->evaluate(['category' => 'Shoe store'])['products.exists']['state']);
    }

    #[DataProvider('photoAges')]
    public function test_photo_recency_steps(int $days, float $share): void
    {
        $results = $this->evaluate(['latest_owner_photo_date' => date('Y-m-d', strtotime("2026-12-01 -{$days} days"))]);
        $this->assertSame($share, $results['photos.recency']['ratio']);
    }

    public static function photoAges(): array
    {
        return [[0, 1.0], [30, 1.0], [31, 0.8], [60, 0.8], [61, 0.6], [90, 0.6], [91, 0.3], [180, 0.3], [181, 0.0]];
    }

    #[DataProvider('postAges')]
    public function test_post_recency_steps(int $days, float $share): void
    {
        $results = $this->evaluate(['posts' => [['date' => date('Y-m-d', strtotime("2026-12-01 -{$days} days"))]]]);
        $this->assertSame($share, $results['posts.recency']['ratio']);
    }

    public static function postAges(): array
    {
        return [[0, 1.0], [14, 1.0], [15, 0.8], [30, 0.8], [31, 0.6], [60, 0.6], [61, 0.3], [90, 0.3], [91, 0.0]];
    }

    public function test_photo_cases(): void
    {
        $none = $this->engine()->score($this->evaluate(['photo_count' => 0]));
        $this->assertSame(0, $none['categories']['photos']['display']);
        $peers = $this->facts()['competitors'];
        foreach ($peers as &$peer) {
            $peer['total_photos'] = 20;
        }
        $results = $this->evaluate(['photo_count' => 40, 'competitors' => $peers, 'latest_owner_photo_date' => '2025-01-01']);
        $this->assertSame('PASS', $results['photos.quantity']['state']);
        $this->assertSame('FAIL', $results['photos.recency']['state']);
        $this->assertSame(0.3, $this->evaluate(['photo_count' => 6, 'competitors' => $peers])['photos.quantity']['ratio']);
        // Undated, or only customer activity: recency is unknown, unless the owner history is complete and empty.
        $this->assertSame('UNKNOWN', $this->evaluate(['latest_public_photo_date' => '2026-11-30'])['photos.recency']['state']);
        $this->assertSame('FAIL', $this->evaluate(['owner_photo_history_complete' => true, 'owner_photo_count' => 0])['photos.recency']['state']);
    }

    public function test_photo_labels_become_states_by_fixed_rules(): void
    {
        $assessor = app(ProfilePhotoAssessor::class);
        $row = fn (string $kind): array => ['kind' => $kind, 'quality' => 'good'];
        $this->assertSame('FAIL', $assessor->results(['images' => [$row('generic'), $row('illustration')], 'variety' => 'PARTIAL'], 2, 6)['photos.authenticity']['state']);
        $this->assertSame('PARTIAL', $assessor->results(['images' => [$row('own_work'), $row('generic')]], 2, 2)['photos.authenticity']['state']);
        $this->assertSame('PASS', $assessor->results(['images' => [$row('own_work')]], 1, 1)['photos.authenticity']['state']);
        $this->assertSame('UNKNOWN', $assessor->results(['images' => [$row('unclear')]], 1, 1)['photos.authenticity']['state']);
        $this->assertSame([], $assessor->results(['images' => [$row('own_work')]], 2, 2));
    }

    public function test_images_are_sent_with_the_prompt(): void
    {
        config(['services.ai_brain.providers.deepseek.api_key' => 'test-key']);
        Http::fake(['*' => Http::response(['choices' => [['message' => ['content' => '{"a":"b"}']]], 'usage' => []])]);
        app(AiProviderRouter::class)->run('deepseek', 'deepseek-flash', ['instructions' => 'i', 'prompt' => 'p', 'images' => ['data:image/jpeg;base64,AA==']], [
            'schema' => ['type' => 'object', 'additionalProperties' => false, 'required' => ['a'], 'properties' => ['a' => ['type' => 'string']]],
        ]);
        Http::assertSent(fn ($request): bool => data_get($request->data(), 'messages.1.content.1.image_url.url') === 'data:image/jpeg;base64,AA==');
    }

    public function test_recent_old_absent_and_unavailable_posts(): void
    {
        $post = fn (string $date): array => ['date' => $date, 'link' => 'https://fixture.example'];
        $recent = $this->evaluate(['posts' => [$post('2026-11-25'), $post('2026-10-20'), $post('2026-09-20')]]);
        foreach (['recency', 'activity_90', 'consistency', 'actions'] as $check) {
            $this->assertSame('PASS', $recent["posts.{$check}"]['state'], $check);
        }
        $old = $this->evaluate(['posts' => [$post('2024-07-06')]]);
        foreach (['recency', 'activity_90', 'consistency'] as $check) {
            $this->assertSame('FAIL', $old["posts.{$check}"]['state'], $check);
        }
        $this->assertSame('FAIL', $this->evaluate(['mode' => 'connected', 'posts' => []])['posts.recency']['state']);
        $this->assertSame('UNKNOWN', $this->evaluate(['posts' => null])['posts.recency']['state']);
        $this->assertSame('UNKNOWN', $this->evaluate(['posts' => []])['posts.recency']['state']);
    }

    public function test_unsupported_ai_assessments_become_unknown(): void
    {
        $valid = app(ProfileScoreAiAssessor::class)->validate([
            ['check_id' => 'description.offerings', 'state' => 'PASS', 'evidence_refs' => ['invented.ref'], 'confidence' => 'high'],
            ['check_id' => 'description.core_business', 'state' => 'PASS', 'evidence_refs' => ['listing.description'], 'confidence' => 'low'],
            ['check_id' => 'description.local_context', 'state' => 'PASS', 'evidence_refs' => ['listing.description'], 'confidence' => 'high'],
            ['check_id' => 'overall.score', 'state' => 'PASS', 'evidence_refs' => ['listing.description'], 'confidence' => 'high'],
        ], ['listing.description']);
        $this->assertSame('UNKNOWN', $valid['description.offerings']['state']);
        $this->assertSame('UNKNOWN', $valid['description.core_business']['state']);
        $this->assertSame('PASS', $valid['description.local_context']['state']);
        $this->assertArrayNotHasKey('overall.score', $valid);
    }
}
