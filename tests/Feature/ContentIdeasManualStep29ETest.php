<?php

namespace Tests\Feature;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\ContentIdeas;
use App\Models\ContentIdea;
use App\Models\Location;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\ContentIdeas\ContentOpportunityMaterializer;
use App\Services\Greplio\ContentIdeas\ContentOpportunityResult;
use App\Services\Greplio\ContentIdeas\CustomerContentIdeaService;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

/**
 * Step 29E — the customer can add their own Content Idea.
 *
 * The customer's text is authoritative, immediately usable through the same
 * Prepare post handoff, and never retired by Greplio's automatic strategist.
 * No provider call happens anywhere in this suite.
 */
class ContentIdeasManualStep29ETest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();
    }

    public function test_the_page_offers_a_primary_add_idea_action(): void
    {
        [$tenant, $user] = $this->actor();
        $this->location($tenant, 'Dental Clinic Demo Postify');
        $this->dashboard($tenant, $user);

        Livewire::test(ContentIdeas::class)
            ->assertActionExists('addIdea')
            ->assertSee('+ Add idea');

        Http::assertNothingSent();
    }

    public function test_a_customer_idea_is_created_as_customer_provided_context(): void
    {
        [$tenant, $user] = $this->actor();
        $location = $this->location($tenant, 'Dental Clinic Demo Postify');
        $this->dashboard($tenant, $user);

        Livewire::test(ContentIdeas::class)
            ->callAction('addIdea', [
                'location_id' => $location->id,
                'topic' => "Simple tips for protecting children's teeth around Halloween",
                'notes' => 'Mention sweets and brushing habits.',
            ])
            ->assertHasNoActionErrors();

        $idea = ContentIdea::query()->where('location_id', $location->id)->firstOrFail();

        $this->assertSame(ContentIdea::ORIGIN_CUSTOMER, $idea->origin);
        $this->assertTrue($idea->isCustomerIdea());
        $this->assertSame("Simple tips for protecting children's teeth around Halloween", $idea->title);
        $this->assertSame('Mention sweets and brushing habits.', $idea->customer_notes);
        $this->assertSame('Your idea', $idea->originLabel());
        $this->assertSame([['label' => 'Your idea']], $idea->evidence_basis);
        $this->assertNull($idea->content_angle);
        /* No Greplio strategy text is invented for a customer idea. */
        $this->assertNull($idea->why_now);
        $this->assertNull($idea->suggested_visual);
        $this->assertSame(ContentIdea::STATUS_POST_NEXT, $idea->status, 'The only idea for the location becomes Post next.');

        $brief = $idea->strategyBrief();
        $this->assertSame('CUSTOMER_PROVIDED', $brief['source']);
        $this->assertSame("Simple tips for protecting children's teeth around Halloween", $brief['topic']);
        $this->assertSame('Mention sweets and brushing habits.', $brief['customer_notes']);
        Http::assertNothingSent();
    }

    public function test_a_customer_idea_never_displaces_greplios_post_next(): void
    {
        [$tenant, $user] = $this->actor();
        $location = $this->location($tenant, 'Rooftop Bars NYC');
        $greplioIdea = ContentIdea::factory()->forLocation($location, 'greplio-post-next')->create([
            'status' => ContentIdea::STATUS_POST_NEXT,
            'origin' => ContentIdea::ORIGIN_GREPLIO,
        ]);
        $this->dashboard($tenant, $user);

        Livewire::test(ContentIdeas::class)
            ->callAction('addIdea', [
                'location_id' => $location->id,
                'topic' => 'Why our terrace is worth a visit in autumn',
            ])
            ->assertHasNoActionErrors();

        $idea = ContentIdea::query()->where('location_id', $location->id)->where('origin', ContentIdea::ORIGIN_CUSTOMER)->firstOrFail();

        $this->assertSame(ContentIdea::STATUS_GOOD_IDEA, $idea->status);
        $this->assertSame(ContentIdea::STATUS_POST_NEXT, $greplioIdea->refresh()->status);
        $this->assertSame(1, ContentIdea::query()->where('location_id', $location->id)->where('status', ContentIdea::STATUS_POST_NEXT)->count());
    }

    public function test_a_customer_idea_survives_the_automatic_strategist(): void
    {
        [$tenant] = $this->actor();
        $location = $this->location($tenant, 'Berăria Veche');

        $customerIdea = app(CustomerContentIdeaService::class)->create($location, 'A note about our new autumn menu');

        $summary = app(ContentOpportunityMaterializer::class)->materialize(
            $location,
            ContentOpportunityResult::fromStructured(['ideas' => [[
                'idea_key' => 'greplio-fresh-idea',
                'title' => 'What guests mention about autumn evenings',
                'why_now' => 'Reviewed recently.',
                'content_angle' => 'Explain the seasonal atmosphere.',
                'key_points' => ['Point one', 'Point two'],
                'suggested_visual' => 'An evening photo of the terrace.',
                'evidence_basis' => [['label' => 'Recent customer reviews', 'detail' => null]],
                'freshness' => ContentIdea::FRESHNESS_EVERGREEN,
                'priority' => 'POST_NEXT',
            ]]], []),
            ['prompt_version' => 'test', 'context_fingerprint' => 'test'],
        );

        $customerIdea->refresh();

        $this->assertTrue($summary['materialized']);
        $this->assertSame(ContentIdea::STATUS_POST_NEXT, $customerIdea->status, 'Greplio must not retire the customer idea.');
        $this->assertNotSame(ContentIdea::STATUS_RETIRED, $customerIdea->status);
    }

    public function test_prepare_post_uses_the_customer_topic_immediately(): void
    {
        [$tenant, $user] = $this->actor();
        $location = $this->location($tenant, 'Dental Clinic Demo Postify');
        $this->dashboard($tenant, $user);

        $idea = app(CustomerContentIdeaService::class)->create($location, 'Halloween treats that are better for teeth');

        $url = ContentIdeas::draftUrl($idea);

        $this->assertNotNull($url);
        $this->assertStringContainsString('content_idea_id='.$idea->getKey(), (string) $url);

        $this->get($url)->assertOk();
        Http::assertNothingSent();
    }

    public function test_a_similar_idea_warns_first_and_add_anyway_keeps_the_customer_wording(): void
    {
        [$tenant, $user] = $this->actor();
        $location = $this->location($tenant, 'Dental Clinic Demo Postify');
        $existing = ContentIdea::factory()->forLocation($location, 'existing-checkups')->create([
            'title' => 'Why regular dental check-ups matter',
            'status' => ContentIdea::STATUS_POST_NEXT,
        ]);
        $this->dashboard($tenant, $user);

        /* Without the explicit override nothing is created. */
        Livewire::test(ContentIdeas::class)
            ->callAction('addIdea', [
                'location_id' => $location->id,
                'topic' => 'The importance of routine dental check-ups',
            ]);

        $this->assertSame(1, ContentIdea::query()->where('location_id', $location->id)->count());

        /* "Add anyway" keeps the customer's wording. */
        Livewire::test(ContentIdeas::class)
            ->callAction('addIdea', [
                'location_id' => $location->id,
                'topic' => 'The importance of routine dental check-ups',
                'add_anyway' => true,
            ]);

        $created = ContentIdea::query()
            ->where('location_id', $location->id)
            ->where('origin', ContentIdea::ORIGIN_CUSTOMER)
            ->firstOrFail();

        $this->assertSame('The importance of routine dental check-ups', $created->title);
        $this->assertSame(ContentIdea::STATUS_POST_NEXT, $existing->refresh()->status);
        $this->assertSame(2, ContentIdea::query()->where('location_id', $location->id)->count());
    }

    public function test_the_owner_can_edit_a_customer_idea_until_it_has_a_draft(): void
    {
        [$tenant, $user] = $this->actor();
        $location = $this->location($tenant, 'Dental Clinic Demo Postify');
        $this->dashboard($tenant, $user);

        $idea = app(CustomerContentIdeaService::class)->create($location, 'First version of the topic', 'Initial note');

        Livewire::test(ContentIdeas::class)
            ->callAction(TestAction::make('editIdea')->arguments(['idea' => $idea->id]), [
                'location_id' => $location->id,
                'topic' => 'Second version of the topic',
                'notes' => 'Updated note',
            ])
            ->assertHasNoActionErrors();

        $idea->refresh();
        $this->assertSame('Second version of the topic', $idea->title);
        $this->assertSame('Updated note', $idea->customer_notes);

        /* Once a draft exists the brief must not change underneath it. */
        app(ContentOpportunityMaterializer::class)->markPrepared($idea, 4242);

        $html = Livewire::test(ContentIdeas::class)->html();
        $this->assertStringNotContainsString('Edit idea', $html);
    }

    public function test_customer_ideas_use_the_same_used_and_dismissed_lifecycle(): void
    {
        [$tenant, $user] = $this->actor();
        $location = $this->location($tenant, 'La Umbreluțe');
        $this->dashboard($tenant, $user);

        $idea = app(CustomerContentIdeaService::class)->create($location, 'What guests ask before visiting');

        /* Dismiss through the page action, then confirm the lifecycle. */
        Livewire::test(ContentIdeas::class)
            ->callAction(TestAction::make('dismissIdea')->arguments(['idea' => $idea->id]), ['reason' => 'not_right_now'])
            ->assertHasNoActionErrors();

        $idea->refresh();
        $this->assertSame(ContentIdea::STATUS_DISMISSED, $idea->status);
        $this->assertSame('not_right_now', $idea->dismissed_reason);

        app(ContentOpportunityMaterializer::class)->markPrepared($idea, 777);
        $this->assertSame(ContentIdea::STATUS_USED, $idea->refresh()->status);
        $this->assertSame(777, (int) $idea->prepared_as_post_id);
    }

    // ── helpers ──────────────────────────────────────────────

    /**
     * @return array{0: Tenant, 1: User}
     */
    private function actor(): array
    {
        $tenant = $this->createTenant();

        return [$tenant, $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
        ])];
    }

    private function location(Tenant $tenant, string $name): Location
    {
        return Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => $name,
        ]);
    }

    private function dashboard(Tenant $tenant, User $user): void
    {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);
    }
}
