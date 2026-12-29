<?php

namespace Tests\Feature;

use App\Constants\PlanPriceType;
use App\Constants\PlanType;
use App\Models\Currency;
use App\Models\Plan;
use App\Models\PlanPrice;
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

    /** The owner restored the SaaSykit homepage with Greplio's two actions on 28 December 2026 (eee819f5). */
    public function test_homepage_keeps_the_restored_design_with_two_acquisition_actions(): void
    {
        $this->get('/')
            ->assertSuccessful()
            ->assertSee('Build your SaaS')
            ->assertSee('Get my free business audit')
            ->assertSee(route('prospect-analysis.index'), false)
            ->assertSee('Connect my Google Business Profile')
            ->assertSee(route('free-audit.connect'), false)
            ->assertSee('id="pricing"', false);
    }

    /** Public pricing must survive a usage price whose plan lost its meter; it used to take the homepage down. */
    public function test_homepage_survives_a_usage_price_without_a_meter(): void
    {
        $plan = Plan::factory()->create(['type' => PlanType::USAGE_BASED->value, 'meter_id' => null, 'is_active' => true, 'is_visible' => true]);
        PlanPrice::create(['plan_id' => $plan->id, 'currency_id' => Currency::where('code', 'USD')->value('id'), 'price' => 4900,
            'price_per_unit' => 10, 'type' => PlanPriceType::USAGE_BASED_PER_UNIT->value]);

        $this->get('/')->assertSuccessful()->assertSee($plan->product->name);

        $plan->prices()->delete();
        $plan->delete();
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
