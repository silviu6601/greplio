<?php

namespace Tests\Feature;

use App\Models\ProspectAuditDraft;
use App\Models\ProspectReport;
use App\Models\ProspectSearch;
use App\Services\Prospects\ProspectAuditDraftService;
use App\Services\Prospects\ProspectIntelligenceException;
use App\Services\Prospects\PublicProspectDiscoveryService;
use Illuminate\Support\Str;

class ProspectAuditJourneyTest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        ProspectAuditDraft::query()->delete();
        ProspectReport::query()->delete();
        ProspectSearch::query()->delete();
    }

    public function test_homepage_uses_greplio_positioning_and_two_acquisition_actions(): void
    {
        $this->get('/')
            ->assertSuccessful()
            ->assertSee('Find out how to get more local customers from Google')
            ->assertSee('Get my free business audit')
            ->assertSee('Connect my Google Business Profile')
            ->assertDontSee('Build your SaaS');
    }

    public function test_audit_journey_renders_four_steps(): void
    {
        config()->set('services.google.maps_browser_key', 'test-browser-key');

        $this->get(route('prospect-analysis.index'))
            ->assertSuccessful()
            ->assertSee('Find your business')
            ->assertSee('Review search focus')
            ->assertSee('Analyze your business')
            ->assertSee('View your growth report')
            ->assertSee('Search for your business by name or address');
    }

    public function test_direct_connect_entry_page_loads(): void
    {
        $this->get(route('free-audit.connect'))
            ->assertSuccessful()
            ->assertSee('Connect your Google Business Profile');
    }

    public function test_draft_open_is_idempotent_and_focus_updates_are_bounded(): void
    {
        $search = $this->search();
        $service = app(ProspectAuditDraftService::class);
        $sessionId = 'session-'.Str::random(48);

        $first = $service->open($search, $search->candidates[0]['key'], $sessionId);
        $second = $service->open($search, $search->candidates[0]['key'], $sessionId);

        $this->assertSame($first->getKey(), $second->getKey());
        $this->assertSame('selected', $first->status);

        $draft = $first->refresh();
        $draft->forceFill([
            'status' => 'ready',
            'keywords' => [
                ['keyword' => 'plumber Chicago', 'selected' => true],
                ['keyword' => 'water heater repair', 'selected' => true],
                ['keyword' => 'drain cleaning', 'selected' => true],
                ['keyword' => 'bathroom remodel', 'selected' => true],
            ],
            'geo_area' => ['locality' => 'Chicago', 'radius_miles' => 10, 'radius_meters' => 16093],
        ])->save();

        try {
            $service->updateFocus($draft, $draft->keywords);
            $this->fail('Expected more than three selected keywords to be rejected.');
        } catch (ProspectIntelligenceException $exception) {
            $this->assertSame('too_many_keywords', $exception->category);
        }

        $service->updateFocus($draft, [
            ['keyword' => 'plumber Chicago', 'selected' => true],
            ['keyword' => 'water heater repair', 'selected' => true],
            ['keyword' => 'drain cleaning', 'selected' => false],
        ]);

        $preliminary = $service->preliminaryForReport($draft->refresh());
        $this->assertSame(['plumber Chicago', 'water heater repair'], $preliminary['keywords']);
        $this->assertSame('Chicago', $preliminary['geo_area']['locality']);
    }

    private function search(): ProspectSearch
    {
        $candidate = [
            'title' => 'North Side Plumbing',
            'address' => '2210 W Fullerton Ave, Chicago, IL 60647',
            'category' => 'Plumber',
            'place_id' => 'ChIJPlumbing',
            'cid' => 'cid-plumbing',
            'location' => ['latitude' => 41.9242, 'longitude' => -87.6847],
        ];
        $key = app(PublicProspectDiscoveryService::class)->listingKey($candidate, $candidate['title'], $candidate['address']);

        return ProspectSearch::query()->create([
            'uuid' => (string) Str::uuid(),
            'query' => $candidate['title'],
            'city' => 'Chicago',
            'status' => 'completed',
            'candidates' => [[
                'key' => $key,
                'name' => $candidate['title'],
                'address' => $candidate['address'],
                'category' => $candidate['category'],
                'place_id' => $candidate['place_id'],
                'cid' => $candidate['cid'],
                'location' => $candidate['location'],
                'search_context' => ['query' => $candidate['title'], 'city' => 'Chicago'],
            ]],
            'expires_at' => now()->addHour(),
        ]);
    }
}
