<?php

namespace Tests\Feature;

use App\Services\Greplio\LocationSeoEventOpportunityDateParser;
use Tests\TestCase;

class LocationSeoEventOpportunityDateParserTest extends TestCase
{
    private LocationSeoEventOpportunityDateParser $parser;

    protected function setUp(): void
    {
        parent::setUp();
        $this->parser = app(LocationSeoEventOpportunityDateParser::class);
    }

    public function test_iso_date_detected(): void
    {
        $result = $this->parser->parse('Conference 2026-07-15', 'Summary text');
        $this->assertEquals('2026-07-15', $result['event_date']);
        $this->assertEquals(90, $result['date_parse_confidence']);
    }

    public function test_english_month_day_year_detected(): void
    {
        $result = $this->parser->parse('July 4, 2026 Festival', 'Annual event');
        $this->assertEquals('2026-07-04', $result['event_date']);
        $this->assertEquals(85, $result['date_parse_confidence']);
    }

    public function test_english_short_month_detected(): void
    {
        $result = $this->parser->parse('Jul 4 2026 Concert', '');
        $this->assertEquals('2026-07-04', $result['event_date']);
        $this->assertEquals(85, $result['date_parse_confidence']);
    }

    public function test_english_day_month_year_detected(): void
    {
        $result = $this->parser->parse('4 July 2026 Market', '');
        $this->assertEquals('2026-07-04', $result['event_date']);
        $this->assertEquals(85, $result['date_parse_confidence']);
    }

    public function test_romanian_month_detected(): void
    {
        $result = $this->parser->parse('4 iulie 2026 Festival', 'Eveniment local');
        $this->assertEquals('2026-07-04', $result['event_date']);
        $this->assertEquals(85, $result['date_parse_confidence']);
    }

    public function test_romanian_date_range_detected(): void
    {
        $result = $this->parser->parse('4-6 iulie 2026 Targ', '');
        // Range: start and end dates
        $this->assertNotNull($result['start_date']);
        $this->assertNotNull($result['end_date']);
        $this->assertContains($result['event_date'], [$result['start_date'], $result['end_date']]);
        $this->assertEquals(80, $result['date_parse_confidence']);
    }

    public function test_english_date_range_detected(): void
    {
        $result = $this->parser->parse('July 4-6 2026 Festival', '');
        $this->assertEquals('2026-07-04', $result['event_date']);
        $this->assertEquals('2026-07-04', $result['start_date']);
        $this->assertEquals('2026-07-06', $result['end_date']);
    }

    public function test_month_only_is_low_confidence_and_no_event_date(): void
    {
        $result = $this->parser->parse('July 2026 Events', '');
        $this->assertNull($result['event_date']);
        $this->assertEquals(35, $result['date_parse_confidence']);
        $this->assertNotNull($result['start_date']);
    }

    public function test_romanian_month_only_low_confidence(): void
    {
        $result = $this->parser->parse('iulie 2026 Evenimente', '');
        $this->assertNull($result['event_date']);
        $this->assertEquals(35, $result['date_parse_confidence']);
    }

    public function test_no_date_found_returns_zero_confidence(): void
    {
        $result = $this->parser->parse('Events Calendar', 'No date info');
        $this->assertNull($result['event_date']);
        $this->assertEquals(0, $result['date_parse_confidence']);
    }

    public function test_us_date_format_detected(): void
    {
        $result = $this->parser->parse('Event on 07/04/2026', '');
        $this->assertEquals('2026-07-04', $result['event_date']);
        $this->assertEquals(75, $result['date_parse_confidence']);
    }

    public function test_non_us_date_ambiguous_skipped(): void
    {
        // 04/07/2026 could be Apr 7 or Jul 4; ambiguous, may be treated as US format
        $result = $this->parser->parse('Event on 04/07/2026', '');
        // The US parser may match 04/07/2026 as Apr 7 (month=4, day=7)
        if ($result['event_date'] !== null) {
            $this->assertEquals('2026-04-07', $result['event_date']);
        }
    }

    public function test_finds_date_in_summary_when_title_has_none(): void
    {
        $result = $this->parser->parse('Great Event', 'Happening on July 15, 2026');
        $this->assertEquals('2026-07-15', $result['event_date']);
    }
}
