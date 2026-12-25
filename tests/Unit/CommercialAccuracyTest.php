<?php

namespace Tests\Unit;

use App\Services\ProfileOptimization\Score\Assessment\HoursSchedule;
use App\Services\ProfileOptimization\Score\Assessment\RelatedListings;
use App\Services\ProfileOptimization\Score\Assessment\SearchDemand;
use Tests\TestCase;

class CommercialAccuracyTest extends TestCase
{
    private const DAY = [['open' => ['hour' => 8, 'minute' => 0], 'close' => ['hour' => 17, 'minute' => 30]]];

    public function test_every_schedule_state_is_told_apart(): void
    {
        $period = fn (int $from, int $to): array => ['open' => ['hour' => $from, 'minute' => 0], 'close' => ['hour' => $to, 'minute' => 0]];
        $read = (new HoursSchedule)->read(['monday' => self::DAY, 'tuesday' => null, 'wednesday' => [$period(0, 24)],
            'thursday' => [$period(18, 2)], 'friday' => [$period(11, 14), $period(17, 22)], 'saturday' => [['open' => ['hour' => 9]]]]);

        $this->assertSame(['open', 'closed', 'open_24', 'overnight', 'split', 'unknown', 'unknown'], array_column($read['days'], 'state'));
        $this->assertSame(5, $read['stated']);
        $this->assertSame(4, $read['open_days']);
        $this->assertStringContainsString('Mon 8 AM–5:30 PM', $read['summary']);
        $this->assertStringContainsString('Fri 11 AM–2 PM and 5 PM–10 PM', $read['summary']);
    }

    public function test_hours_that_were_not_returned_are_unknown_and_not_closed(): void
    {
        $read = (new HoursSchedule)->read(null);
        $this->assertFalse($read['known']);
        $this->assertSame('', $read['summary']);
    }

    public function test_hours_read_in_a_holiday_week_are_flagged(): void
    {
        $hours = new HoursSchedule;
        $this->assertSame('Christmas Eve', $hours->read(['monday' => null], '2026-12-24T10:00:00Z')['holiday']);
        $this->assertSame('Thanksgiving', $hours->read(['monday' => null], '2026-11-23T10:00:00Z')['holiday']);
        $this->assertNull($hours->read(['monday' => null], '2026-03-02T10:00:00Z')['holiday']);
    }

    public function test_a_listing_at_the_same_address_or_website_is_not_a_competitor(): void
    {
        $split = (new RelatedListings)->split(['place_id' => 'me', 'name' => 'Acme Hotel', 'address' => '127 W Huron St, Chicago', 'website' => 'https://www.acme.test/x'], [
            ['place_id' => 'me', 'name' => 'Me'],
            ['place_id' => 'a', 'name' => 'Acme Rooftop', 'address' => '127 W Huron St, Chicago'],
            ['place_id' => 'd', 'name' => 'Neighbour Hotel', 'address' => '127 W Huron St, Chicago'],
            ['place_id' => 'b', 'name' => 'Branch', 'address' => '9 Elm St', 'website' => 'http://acme.test'],
            ['place_id' => 'c', 'name' => 'Rival', 'address' => '1 Oak St', 'website' => 'http://rival.test'],
        ]);
        $this->assertSame(['Acme Rooftop', 'Branch'], array_column($split['related'], 'name'));
        $this->assertSame(['Neighbour Hotel', 'Rival'], array_column($split['others'], 'name'));
    }

    public function test_demand_keeps_price_research_and_excluded_searches_apart_from_opportunities(): void
    {
        $months = array_map(fn (int $m): array => ['year' => 2026, 'month' => $m, 'search_volume' => $m > 9 ? 300 : 100], range(1, 12));
        $rows = (new SearchDemand)->rows(
            [['keyword' => 'plumber near me', 'search_volume' => 90, 'monthly_searches' => $months], ['keyword' => 'plumber rates', 'search_volume' => 20], ['keyword' => 'pipe song', 'search_volume' => null]],
            ['acquisition_keywords' => [['keyword' => 'plumber near me']], 'rejected_candidates' => [['keyword' => 'pipe song']]],
            [['keyword' => 'plumber near me', 'found' => 40, 'top3' => 5, 'total' => 100]],
            ['Plumber'],
        );
        $this->assertSame(['customer', 'price', 'excluded'], array_column($rows, 'group'));
        $this->assertSame([5, null, null], array_column($rows, 'top3'));
        $this->assertSame('higher lately', $rows[0]['trend']);
        $this->assertNull($rows[2]['volume']);
    }

    public function test_different_services_with_the_same_estimate_both_stay(): void
    {
        $row = fn (string $k): array => ['keyword' => $k, 'volume' => 880, 'total' => null];
        $this->assertCount(2, (new SearchDemand)->distinct([$row('plumbing repair near me'), $row('tiling near me')], 'New York'));
    }

    public function test_word_order_and_city_variants_are_one_row(): void
    {
        $row = fn (string $k): array => ['keyword' => $k, 'volume' => 720, 'total' => null];
        $this->assertCount(1, (new SearchDemand)->distinct([$row('barbecue restaurant austin tx'), $row('bbq restaurant in austin tx'), $row('barbecue restaurant in austin')], 'Austin'));
    }
}
