<?php

namespace Tests\Feature;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\ContentIdeas;
use App\Models\BusinessProfileSnapshot;
use App\Models\ContentIdea;
use App\Models\Location;
use App\Models\LocationSeoSuggestion;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\ContentIdeas\ContentIdeaVisualGuidance;
use App\Services\Greplio\ContentIdeas\ContentIdeaVisualGuidanceService;
use App\Services\Greplio\ContentIdeas\ContentOpportunityIntelligenceEngine;
use App\Services\Greplio\ContentIdeas\ContentOpportunityMaterializer;
use App\Services\Greplio\GooglePostCopyContextBuilder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

/**
 * Step 29B — Content Ideas production + KISS "What to post next".
 *
 * No external provider call: only stored ideas, the page, the lifecycle and the
 * strategy-brief handoff are exercised.
 */
class ContentIdeasStep29BTest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Http::fake();
    }

    public function test_the_prompt_never_claims_unverified_urgency(): void
    {
        $prompt = (string) app(ContentOpportunityIntelligenceEngine::class)->promptForArtifact()['system'];

        $this->assertSame('content-opportunity:v3', ContentOpportunityIntelligenceEngine::PROMPT_VERSION);
        $this->assertStringContainsString('Never claim a rush, deadline, shortage or time pressure', $prompt);
        $this->assertStringContainsString('year-end rush', $prompt);
    }

    public function test_the_page_uses_the_customer_language_for_the_idea_brief(): void
    {
        [$tenant, $user] = $this->actor();
        $location = $this->location($tenant, 'KISS Location');

        ContentIdea::factory()->forLocation($location, 'kiss-post-next')->create([
            'title' => 'Why gums can bleed even when a tooth does not hurt',
            'why_now' => 'A useful piece of preventive education that has not been covered recently.',
            'suggested_visual' => 'A simple close-up of a toothbrush and toothpaste.',
        ]);

        ContentIdea::factory()->forLocation($location, 'kiss-good-idea')->create([
            'status' => ContentIdea::STATUS_GOOD_IDEA,
            'title' => 'What happens during a routine dental cleaning?',
        ]);

        $this->actingAs($user);
        $this->dashboardTenant($tenant);

        Livewire::test(ContentIdeas::class)
            ->assertSee('Useful things worth publishing')
            ->assertSee('Worth preparing')
            ->assertSee('Why now')
            ->assertSee('Prepare post')
            ->assertSee('Why gums can bleed even when a tooth does not hurt');
    }

    public function test_visual_guidance_never_turns_external_photos_into_reusable_assets(): void
    {
        [$tenant] = $this->actor();
        $location = $this->location($tenant, 'Visual Location');

        $idea = ContentIdea::factory()->forLocation($location, 'visual-idea')->create([
            'suggested_visual' => 'A photo of the outdoor seating area.',
        ]);

        $service = app(ContentIdeaVisualGuidanceService::class);

        // No verified profile photos and no tenant-controlled asset.
        $this->assertSame(ContentIdeaVisualGuidance::ASSET_NONE, $service->resolve($idea)->assetState);
        $this->assertStringContainsString('if you have one', $service->resolve($idea)->customerText);

        // Hundreds of Google profile photos are external imagery: the subject may
        // be suggested, but the image is never offered for reuse.
        BusinessProfileSnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'raw_payload' => [
                'total_photos' => 412,
                'main_image' => 'https://lh3.googleusercontent.com/gps-cs-s/example-photo',
            ],
            'synced_at' => now(),
        ]);

        $guidance = $service->resolve($idea);

        $this->assertSame(ContentIdeaVisualGuidance::ASSET_REFERENCE_ONLY, $guidance->assetState);
        $this->assertNull($guidance->reusableAssetId);
        $this->assertStringNotContainsString('existing photo', $guidance->customerText);
        $this->assertStringContainsString('A real photo of your own would work well here.', $guidance->customerText);

        // A street-view thumbnail of the address is not the business's own photo.
        BusinessProfileSnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'raw_payload' => [
                'total_photos' => 1,
                'main_image' => 'https://streetviewpixels-pa.googleapis.com/v1/thumbnail?panoid=abc',
            ],
            'synced_at' => now()->addMinute(),
        ]);

        $this->assertSame(ContentIdeaVisualGuidance::ASSET_NONE, $service->resolve($idea)->assetState);
    }

    public function test_dismissing_the_post_next_promotes_the_next_good_idea(): void
    {
        [$tenant, $user] = $this->actor();
        $location = $this->location($tenant, 'Dismiss Location');

        $postNext = ContentIdea::factory()->forLocation($location, 'dismiss-post-next')->create([
            'status' => ContentIdea::STATUS_POST_NEXT,
        ]);
        $goodIdea = ContentIdea::factory()->forLocation($location, 'dismiss-good-idea')->create([
            'status' => ContentIdea::STATUS_GOOD_IDEA,
        ]);

        $this->actingAs($user);
        $this->dashboardTenant($tenant);

        Livewire::test(ContentIdeas::class)
            ->callAction(TestAction::make('dismissIdea')->arguments(['idea' => $postNext->id]), ['reason' => 'not_relevant'])
            ->assertHasNoActionErrors();

        $postNext->refresh();
        $goodIdea->refresh();

        $this->assertSame(ContentIdea::STATUS_DISMISSED, $postNext->status);
        $this->assertSame('not_relevant', $postNext->dismissed_reason);
        $this->assertSame(ContentIdea::STATUS_POST_NEXT, $goodIdea->status);
        $this->assertSame(1, ContentIdea::query()->where('location_id', $location->id)->where('status', ContentIdea::STATUS_POST_NEXT)->count());
    }

    public function test_preparing_a_post_from_the_post_next_promotes_the_next_good_idea(): void
    {
        [$tenant] = $this->actor();
        $location = $this->location($tenant, 'Handoff Location');

        $postNext = ContentIdea::factory()->forLocation($location, 'handoff-post-next')->create([
            'status' => ContentIdea::STATUS_POST_NEXT,
        ]);
        $goodIdea = ContentIdea::factory()->forLocation($location, 'handoff-good-idea')->create([
            'status' => ContentIdea::STATUS_GOOD_IDEA,
        ]);

        app(ContentOpportunityMaterializer::class)->markPrepared($postNext, 4242);

        $postNext->refresh();
        $goodIdea->refresh();

        $this->assertSame(ContentIdea::STATUS_USED, $postNext->status);
        $this->assertSame(4242, (int) $postNext->prepared_as_post_id);
        $this->assertSame(ContentIdea::STATUS_POST_NEXT, $goodIdea->status);
    }

    public function test_a_post_prepared_from_a_content_idea_carries_the_strategy_brief(): void
    {
        [$tenant] = $this->actor();
        $location = $this->location($tenant, 'Brief Location');

        $idea = ContentIdea::factory()->forLocation($location, 'brief-idea')->create([
            'status' => ContentIdea::STATUS_POST_NEXT,
            'title' => 'Back-to-school dental check-ups',
            'why_now' => 'September is when families turn to routine health checks.',
            'content_angle' => 'A calm reminder about routine prevention.',
            'key_points' => ['What a check-up covers', 'Why prevention is easier than treatment'],
            'suggested_visual' => 'A real photo of the clinic reception area.',
            'evidence_basis' => [['label' => 'Evergreen education', 'detail' => 'General dental guidance']],
        ]);

        $post = LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'google_post',
            'post_source' => 'content_idea',
            'post_source_record_id' => $idea->getKey(),
        ]);

        $context = app(GooglePostCopyContextBuilder::class)->build($post);
        $brief = $context['content_strategy_brief'];

        $this->assertIsArray($brief);
        $this->assertSame($idea->getKey(), $brief['content_idea_id']);
        $this->assertSame('Back-to-school dental check-ups', $brief['topic']);
        $this->assertSame('A calm reminder about routine prevention.', $brief['content_angle']);
        $this->assertCount(2, $brief['key_points']);
        $this->assertSame(['Evergreen education'], $brief['evidence_labels']);
        $this->assertSame('A real photo of the clinic reception area.', $brief['suggested_visual']);
        $this->assertSame('Brief Location', $brief['business']['location']);
        $this->assertSame('Your content idea', $post->customerSourceLabel());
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

    private function dashboardTenant(Tenant $tenant): void
    {
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);
    }
}
