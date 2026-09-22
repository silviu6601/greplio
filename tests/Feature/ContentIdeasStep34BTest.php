<?php

namespace Tests\Feature;

use App\Models\ContentIdea;
use App\Models\ContentIdeaRefreshState;
use App\Models\Location;
use App\Models\LocationContentIdea;
use App\Models\LocationSeoSuggestion;
use App\Models\Review;
use App\Models\Tenant;
use App\Services\Greplio\BundleGooglePostPublisher;
use App\Services\Greplio\ContentIdeas\ContentOpportunityEligibility;
use App\Services\Greplio\ContentIdeas\ContentOpportunityFactsBuilder;
use App\Services\Greplio\ContentIdeas\ContentOpportunityGroundingGuard;
use App\Services\Greplio\ContentIdeas\ContentOpportunityHistory;
use App\Services\Greplio\ContentIdeas\ContentOpportunityMaterializer;
use App\Services\Greplio\ContentIdeas\ContentOpportunityPoolService;
use App\Services\Greplio\ContentIdeas\ContentOpportunityPreparedStateResolver;
use App\Services\Greplio\ContentIdeas\ContentOpportunityResult;
use Illuminate\Console\Scheduling\Schedule;

/**
 * Step 34B — freshness, eligibility, repetition and prepared-state truth.
 *
 * No provider calls: the eligibility/history services are deterministic.
 */
class ContentIdeasStep34BTest extends FeatureTest
{
    public function test_the_content_ideas_freshness_refresh_is_actually_scheduled(): void
    {
        $commands = collect(app(Schedule::class)->events())
            ->map(fn ($event): string => (string) $event->command)
            ->implode("\n");

        $this->assertStringContainsString('greplio:content-ideas:queue-stale', $commands);
        $this->assertStringContainsString('--all-tenants', $commands);
    }

    public function test_eligibility_rejects_generic_evergreen_education(): void
    {
        $location = $this->groundedLocation('Generic Only Clinic');

        $verdict = app(ContentOpportunityEligibility::class)->evaluateCandidate(
            $location,
            $this->facts($location),
            $this->candidate('Dental X-rays explained', 'Patients often wonder about X-rays.', [['label' => 'Evergreen education', 'detail' => 'General dental education.']]),
            [],
        );

        $this->assertFalse($verdict['eligible']);
        $this->assertSame('monitoring', $verdict['state']);
        $this->assertContains('no_supported_signal', $verdict['reasons']);
    }

    public function test_eligibility_rejects_absence_of_content_as_a_why_now(): void
    {
        $location = $this->groundedLocation('Absence Reason Bar');

        $verdict = app(ContentOpportunityEligibility::class)->evaluateCandidate(
            $location,
            $this->facts($location),
            $this->candidate('Bar etiquette in Iasi', 'No posts are published yet, so this guide helps.'),
            [],
        );

        $this->assertFalse($verdict['eligible']);
        $this->assertSame('why_now_is_absence_of_content', $verdict['why_now_verdict']);
    }

    public function test_eligibility_rejects_a_single_thin_review_signal(): void
    {
        $location = $this->location('Thin Review Bar');
        Review::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'rating' => 4,
            'review_text' => 'Nice.',
            'reviewed_at' => now()->subDays(2),
        ]);

        $verdict = app(ContentOpportunityEligibility::class)->evaluateCandidate(
            $location,
            $this->facts($location),
            $this->candidate('What makes this bar welcoming'),
            [],
        );

        $this->assertFalse($verdict['eligible']);
        $this->assertSame(ContentOpportunityEligibility::SIGNAL_WEAK, $verdict['signal_strength']);
    }

    public function test_eligibility_accepts_a_recurring_review_theme(): void
    {
        $location = $this->groundedLocation('Grounded Restaurant');

        $verdict = app(ContentOpportunityEligibility::class)->evaluateCandidate(
            $location,
            $this->facts($location),
            $this->candidate('Why guests mention the relaxed atmosphere'),
            [],
        );

        $this->assertTrue($verdict['eligible']);
        $this->assertSame(ContentOpportunityEligibility::SIGNAL_STRONG, $verdict['signal_strength']);
        $this->assertSame('worth_preparing', $verdict['state']);
    }

    public function test_the_same_idea_returning_under_a_new_key_is_suppressed(): void
    {
        $location = $this->groundedLocation('Recycling Bar');

        ContentIdea::factory()->forLocation($location, 'busy-evening-pace')->create([
            'status' => ContentIdea::STATUS_RETIRED,
            'title' => 'What a crowded weeknight is actually like',
            'evidence_basis' => [['label' => 'Recent customer reviews', 'detail' => 'Crowded evenings.']],
        ]);

        $verdict = app(ContentOpportunityEligibility::class)->evaluateCandidate(
            $location,
            $this->facts($location),
            $this->candidate('What a crowded weeknight is actually like here', 'Reviews mention crowded evenings.', [['label' => 'Recent customer reviews', 'detail' => 'Crowded evenings.']]),
            app(ContentOpportunityHistory::class)->forLocation($location),
        );

        $this->assertFalse($verdict['eligible']);
        $this->assertSame('same_idea', $verdict['repeat']['verdict']);
        $this->assertContains('repeat_of_existing_topic', $verdict['reasons']);
    }

    public function test_a_materially_new_angle_on_a_covered_subject_is_allowed(): void
    {
        $location = $this->groundedLocation('New Angle Bar');

        ContentIdea::factory()->forLocation($location, 'autumn-evenings')->create([
            'status' => ContentIdea::STATUS_RETIRED,
            'title' => 'Autumn evenings at the bar',
            'evidence_basis' => [['label' => 'Seasonal opportunity', 'detail' => 'Autumn.']],
        ]);

        LocationContentIdea::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'content' => 'Sunday brunch every Sunday from 10:00 to 15:00.',
            'source_type' => 'content_idea',
            'status' => LocationContentIdea::STATUS_AVAILABLE,
        ]);

        $verdict = app(ContentOpportunityEligibility::class)->evaluateCandidate(
            $location,
            $this->facts($location),
            $this->candidate('Autumn evenings at the bar: the new Sunday brunch', 'The customer-approved Sunday brunch source is current.', [['label' => 'Approved content idea', 'detail' => 'Sunday brunch every Sunday.']]),
            app(ContentOpportunityHistory::class)->forLocation($location),
        );

        $this->assertTrue($verdict['repeat']['verdict'] === 'new_angle', json_encode($verdict['repeat']));
        $this->assertTrue($verdict['eligible'], json_encode($verdict['reasons']));
    }

    public function test_a_published_google_post_is_part_of_the_repetition_history(): void
    {
        $location = $this->groundedLocation('Published Post Bar');

        LocationSeoSuggestion::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'suggestion_type' => 'google_post',
            'status' => 'suggested',
            'title' => 'Sunday brunch returns every Sunday',
            'suggested_post_text' => 'Brunch returns every Sunday from ten to three.',
            'publish_status' => BundleGooglePostPublisher::STATUS_PUBLISHED,
        ]);

        $verdict = app(ContentOpportunityEligibility::class)->evaluateCandidate(
            $location,
            $this->facts($location),
            $this->candidate('Sunday brunch returns every Sunday', 'The brunch is available every Sunday.', [['label' => 'Recent customer reviews', 'detail' => 'Guests mention brunch.']]),
            app(ContentOpportunityHistory::class)->forLocation($location),
        );

        $this->assertSame('same_idea', $verdict['repeat']['verdict']);
    }

    public function test_overdue_stale_ideas_stop_presenting_as_current(): void
    {
        $location = $this->groundedLocation('Overdue Location');

        $idea = ContentIdea::factory()->forLocation($location, 'overdue-idea')->create([
            'status' => ContentIdea::STATUS_POST_NEXT,
            'context_fingerprint' => 'stale-fingerprint',
            'last_refreshed_at' => now()->subDays(30),
        ]);

        $suppressed = app(ContentOpportunityPoolService::class)->suppressOverdue($location->tenant, 14);

        $this->assertSame(1, $suppressed);
        $this->assertSame(ContentIdea::STATUS_RETIRED, $idea->refresh()->status);
        $this->assertSame('stale_context', $idea->retired_reason);
    }

    public function test_recent_stale_ideas_are_kept_until_the_refresh_runs(): void
    {
        $location = $this->groundedLocation('Fresh Enough Location');

        $idea = ContentIdea::factory()->forLocation($location, 'recent-idea')->create([
            'status' => ContentIdea::STATUS_POST_NEXT,
            'context_fingerprint' => 'stale-fingerprint',
            'last_refreshed_at' => now()->subDay(),
        ]);

        $this->assertSame(0, app(ContentOpportunityPoolService::class)->suppressOverdue($location->tenant, 14));
        $this->assertSame(ContentIdea::STATUS_POST_NEXT, $idea->refresh()->status);
    }

    public function test_the_queue_stale_command_supports_every_tenant(): void
    {
        $this->groundedLocation('All Tenants A');
        $this->groundedLocation('All Tenants B');

        $this->artisan('greplio:content-ideas:queue-stale', ['--all-tenants' => true, '--dry-run' => true])
            ->assertSuccessful()
            ->expectsOutputToContain('stale_locations:');
    }

    public function test_an_empty_pool_is_remembered_as_monitoring_and_not_refreshed_again(): void
    {
        $location = $this->groundedLocation('Monitoring Location');
        $pool = app(ContentOpportunityPoolService::class);
        $fingerprint = $this->facts($location)['fingerprint'];

        $this->assertFalse($pool->poolIsCurrent($location, $fingerprint), 'an unrecorded empty pool needs one analysis');

        $pool->markAnalyzed($location, $fingerprint);

        $this->assertTrue($pool->poolIsCurrent($location, $fingerprint));
        $this->assertFalse($pool->locationIsStale($location));
        $this->assertSame(
            ContentIdeaRefreshState::STATUS_MONITORING,
            ContentIdeaRefreshState::query()->where('location_id', $location->id)->value('status'),
        );

        /* A changed grounded context must queue a new analysis. */
        $this->assertFalse($pool->poolIsCurrent($location, 'fingerprint-from-an-older-context'));
        $this->assertTrue($pool->locationIsStale($location) === false);
    }

    public function test_the_materializer_never_keeps_an_ungrounded_idea(): void
    {
        $location = $this->groundedLocation('Materializer Location');

        $summary = app(ContentOpportunityMaterializer::class)->materialize(
            $location,
            ContentOpportunityResult::fromStructured(['ideas' => [
                $this->candidate('Dental X-rays explained', 'Patients often wonder about X-rays.', [['label' => 'Evergreen education', 'detail' => 'General dental education.']], 'POST_NEXT'),
            ]], []),
            [
                'prompt_version' => 'content-opportunity:v3',
                'context_fingerprint' => $this->facts($location)['fingerprint'],
                'facts_context' => $this->facts($location),
            ],
        );

        $this->assertTrue($summary['materialized']);
        $this->assertSame(0, $summary['created']);
        $this->assertSame(0, ContentIdea::query()->where('location_id', $location->id)->active()->count());
        $this->assertArrayHasKey('dental-x-rays-explained', $summary['suppressed']);
    }

    public function test_the_grounding_guard_no_longer_flags_fair_picture_or_a_generic_role_noun(): void
    {
        $guard = app(ContentOpportunityGroundingGuard::class);
        $facts = ['business' => ['google_description' => 'A dental clinic in Iasi.']];

        $fairPicture = $guard->evaluate([[
            'title' => 'What this experience is really like',
            'why_now' => 'Recent reviews give a fair picture of the visit.',
            'content_angle' => 'A fair picture of the experience.',
        ]], $facts);

        $genericDentist = $guard->evaluate([[
            'title' => 'Dental X-rays: why your dentist may recommend them',
            'why_now' => 'Patients ask their dentist about X-rays.',
            'content_angle' => 'Explain what a dentist looks for.',
        ]], $facts);

        $this->assertSame(0, $fairPicture['summary']['unsupported_facts'], json_encode($fairPicture['findings']));
        $this->assertSame(0, $genericDentist['summary']['unsupported_facts'], json_encode($genericDentist['findings']));
    }

    public function test_the_grounding_guard_still_flags_genuinely_invented_claims(): void
    {
        $guard = app(ContentOpportunityGroundingGuard::class);
        $facts = ['business' => ['google_description' => 'A dental clinic in Iasi.']];

        $inventedStaff = $guard->evaluate([[
            'title' => 'Meet our new chef Marco',
            'why_now' => 'Our new chef joined us.',
            'content_angle' => 'Introduce our new chef.',
        ]], $facts);

        $inventedEvent = $guard->evaluate([[
            'title' => 'Join us at the autumn street fair',
            'why_now' => 'The street fair is coming.',
            'content_angle' => 'Invite people to the street fair.',
        ]], $facts);

        $this->assertSame(1, $inventedStaff['summary']['unsupported_facts'], json_encode($inventedStaff['findings']));
        $this->assertSame(1, $inventedEvent['summary']['unsupported_facts'], json_encode($inventedEvent['findings']));
    }

    public function test_an_existing_usable_draft_turns_the_topic_into_ready_for_you(): void
    {
        $location = $this->groundedLocation('Brunch Rooftop NYC');

        LocationContentIdea::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'content' => 'Sunday brunch starts September 6, available every Sunday 10:00-15:00.',
            'source_type' => 'content_idea',
            'status' => LocationContentIdea::STATUS_AVAILABLE,
        ]);

        LocationSeoSuggestion::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'suggestion_type' => 'google_post',
            'status' => 'suggested',
            'title' => 'Sunday brunch starts September 6',
            'suggested_post_text' => 'Sunday brunch returns every Sunday from 10:00 to 15:00 starting September 6.',
            'publish_status' => BundleGooglePostPublisher::STATUS_READY,
        ]);

        $idea = ContentIdea::factory()->forLocation($location, 'sunday-rooftop-brunch-guide')->create([
            'status' => ContentIdea::STATUS_RETIRED,
            'title' => 'What to expect from Sunday brunch on the rooftop terrace',
            'why_now' => 'Sunday brunch is now running every Sunday from 10:00 to 15:00.',
            'evidence_basis' => [
                ['label' => 'Customer-approved content idea', 'detail' => 'Sunday brunch starts September 6, available every Sunday 10:00-15:00.'],
                ['label' => 'Recent customer reviews', 'detail' => 'Guests mention lively noise and terrace seating.'],
            ],
        ]);

        $summary = app(ContentOpportunityMaterializer::class)->materialize(
            $location,
            ContentOpportunityResult::fromStructured(['ideas' => []], []),
            [
                'prompt_version' => 'content-opportunity:v3',
                'context_fingerprint' => $this->facts($location)['fingerprint'],
                'facts_context' => $this->facts($location),
            ],
        );

        $idea->refresh();

        $this->assertSame(ContentIdea::STATUS_POST_NEXT, $idea->status);
        $this->assertNotNull($idea->prepared_as_post_id);
        $this->assertSame('usable_draft_already_waiting', $summary['ready_for_you'][0]['reason']);
        $this->assertNull($idea->retired_at);

        $state = app(ContentOpportunityPreparedStateResolver::class)->resolve($idea);
        $this->assertTrue($state->isReadyForYou());
    }

    // ── helpers ──────────────────────────────────────────────

    private function location(string $name): Location
    {
        $tenant = Tenant::factory()->create();

        return Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => $name,
            'city' => 'Iași',
        ]);
    }

    private function groundedLocation(string $name): Location
    {
        $location = $this->location($name);

        foreach ([0, 4] as $daysAgo) {
            Review::factory()->create([
                'tenant_id' => $location->tenant_id,
                'location_id' => $location->id,
                'rating' => 5,
                'review_text' => 'Friendly staff and a relaxed atmosphere; the same thing guests keep mentioning.',
                'reviewed_at' => now()->subDays($daysAgo),
            ]);
        }

        return $location;
    }

    /**
     * @return array<string, mixed>
     */
    private function facts(Location $location): array
    {
        return app(ContentOpportunityFactsBuilder::class)->build($location);
    }

    /**
     * @param  array<int, array<string, string>>|null  $evidence
     * @return array<string, mixed>
     */
    private function candidate(string $title, string $whyNow = 'Guests mention this right now.', ?array $evidence = null, string $priority = 'POST_NEXT'): array
    {
        return [
            'idea_key' => str($title)->slug()->toString(),
            'title' => $title,
            'why_now' => $whyNow,
            'content_angle' => 'Explain it in plain language.',
            'key_points' => ['First point', 'Second point'],
            'suggested_visual' => 'A current photo.',
            'evidence_basis' => $evidence ?? [['label' => 'Recent customer reviews', 'detail' => 'Two recent reviews mention the atmosphere.']],
            'freshness' => 'evergreen',
            'priority' => $priority,
        ];
    }
}
