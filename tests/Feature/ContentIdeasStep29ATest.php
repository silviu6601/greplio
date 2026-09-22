<?php

namespace Tests\Feature;

use App\Console\Commands\GreplioContentIdeasArchiveCommand;
use App\Constants\GreplioAiTask;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\ContentIdeas;
use App\Filament\Dashboard\Resources\GooglePosts\Pages\CreateGooglePost;
use App\Filament\Dashboard\Resources\LocationSeoSuggestions\LocationSeoSuggestionResource;
use App\Http\Controllers\Greplio\ContentIdeasArchiveDownloadController;
use App\Jobs\Greplio\AnalyzeContentOpportunitiesJob;
use App\Models\ContentIdea;
use App\Models\Location;
use App\Models\LocationSeoSuggestion;
use App\Models\Review;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\Ai\GreplioAiException;
use App\Services\Greplio\Ai\GreplioAiResult;
use App\Services\Greplio\Ai\GreplioAiRouter;
use App\Services\Greplio\BundleGooglePostPublisher;
use App\Services\Greplio\ContentIdeas\ContentOpportunityFactsBuilder;
use App\Services\Greplio\ContentIdeas\ContentOpportunityIntelligenceEngine;
use App\Services\Greplio\ContentIdeas\ContentOpportunityMaterializer;
use App\Services\Greplio\ContentIdeas\ContentOpportunityPoolService;
use App\Services\Greplio\ContentIdeas\ContentOpportunityResult;
use App\Services\TenantPermissionService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Mockery\MockInterface;

/**
 * Step 29A — Content Ideas (VNext + KISS UX).
 *
 * No external provider calls: HTTP is faked and the AI router is mocked. The
 * tests cover the engine contract, the small active set, the human lifecycle,
 * the async fingerprint gate and the real customer page/route.
 */
class ContentIdeasStep29ATest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Http::fake();
    }

    public function test_result_normalization_enforces_the_bounded_vocabulary_and_limits(): void
    {
        $result = ContentOpportunityResult::fromStructured([
            'ideas' => [
                $this->idea('Show what a first visit looks like', 'POST_NEXT'),
                $this->idea('What to expect on your first appointment', 'POST_NEXT'),
                $this->idea('Meet the team behind the counter', 'GOOD_IDEA'),
                $this->idea('A fourth idea that must be dropped', 'GOOD_IDEA'),
                ['title' => 'Missing everything else'],
            ],
        ], ['prompt_version' => 'test']);

        $this->assertFalse($result->hasFailed());
        $this->assertCount(3, $result->ideas);
        $this->assertSame(ContentIdea::STATUS_POST_NEXT, $result->ideas[0]['status']);
        $this->assertSame(ContentIdea::STATUS_GOOD_IDEA, $result->ideas[1]['status']);
        $this->assertSame(ContentIdea::STATUS_GOOD_IDEA, $result->ideas[2]['status']);

        foreach ($result->ideas as $idea) {
            $this->assertGreaterThanOrEqual(2, count($idea['key_points']));
            $this->assertLessThanOrEqual(4, count($idea['key_points']));
            $this->assertNotSame('', $idea['idea_key']);
            $this->assertNotEmpty($idea['evidence_basis']);
            $this->assertContains($idea['freshness'], [ContentIdea::FRESHNESS_EVERGREEN, ContentIdea::FRESHNESS_TIME_SENSITIVE]);
        }

        // No strong idea is a valid answer and must never be padded.
        $empty = ContentOpportunityResult::fromStructured(['ideas' => []], []);
        $this->assertSame([], $empty->ideas);
        $this->assertFalse($empty->hasFailed());
    }

    public function test_materializer_keeps_one_post_next_and_at_most_two_good_ideas(): void
    {
        [$tenant] = $this->actor();
        $location = $this->location($tenant, 'Rooftop Bars NYC');

        $summary = app(ContentOpportunityMaterializer::class)->materialize(
            $location,
            ContentOpportunityResult::fromStructured(['ideas' => $this->threeIdeas()], []),
            $this->context($location, 'deepseek', 'deepseek-v4-pro'),
        );

        $this->assertTrue($summary['materialized']);
        $this->assertSame(3, $summary['created']);
        $this->assertSame(1, ContentIdea::query()->where('location_id', $location->id)->where('status', ContentIdea::STATUS_POST_NEXT)->count());
        $this->assertSame(2, ContentIdea::query()->where('location_id', $location->id)->where('status', ContentIdea::STATUS_GOOD_IDEA)->count());
    }

    public function test_a_refresh_updates_the_same_idea_instead_of_duplicating_it(): void
    {
        [$tenant] = $this->actor();
        $location = $this->location($tenant, 'Berăria Veche');
        $materializer = app(ContentOpportunityMaterializer::class);
        $result = ContentOpportunityResult::fromStructured(['ideas' => $this->threeIdeas()], []);

        $materializer->materialize($location, $result, $this->context($location));
        $summary = $materializer->materialize($location, $result, $this->context($location));

        $this->assertSame(0, $summary['created']);
        $this->assertSame(3, $summary['updated']);
        $this->assertSame(3, ContentIdea::query()->where('location_id', $location->id)->count());
        $this->assertSame(0, $summary['retired']);
    }

    public function test_a_stale_idea_is_retired_but_kept_as_history(): void
    {
        [$tenant] = $this->actor();
        $location = $this->location($tenant, 'La Umbreluțe');
        $materializer = app(ContentOpportunityMaterializer::class);

        $materializer->materialize($location, ContentOpportunityResult::fromStructured(['ideas' => $this->threeIdeas()], []), $this->context($location));

        $summary = $materializer->materialize($location, ContentOpportunityResult::fromStructured([
            'ideas' => [array_merge($this->idea('A brand new seasonal idea', 'POST_NEXT', 'brand-new-seasonal-idea'), [
                'evidence_basis' => [['label' => 'Recent customer reviews', 'detail' => 'A reviewer this week described a seasonal evening out.']],
            ])],
        ], []), $this->context($location));

        $this->assertSame(3, $summary['retired']);
        $this->assertSame(1, $summary['active']);
        $this->assertSame(3, ContentIdea::query()->where('location_id', $location->id)->where('status', ContentIdea::STATUS_RETIRED)->count());
        $this->assertNotNull(ContentIdea::query()->where('location_id', $location->id)->where('status', ContentIdea::STATUS_RETIRED)->first()?->retired_at);
        $this->assertSame(1, ContentIdea::query()->where('location_id', $location->id)->active()->count());
        $this->assertSame(4, ContentIdea::query()->where('location_id', $location->id)->count());
    }

    public function test_used_and_dismissed_ideas_never_return_automatically(): void
    {
        [$tenant] = $this->actor();
        $location = $this->location($tenant, 'RoofTop at Exchange Place');
        $materializer = app(ContentOpportunityMaterializer::class);
        $result = ContentOpportunityResult::fromStructured(['ideas' => $this->threeIdeas()], []);

        $materializer->materialize($location, $result, $this->context($location));

        $used = ContentIdea::query()->where('location_id', $location->id)->where('status', ContentIdea::STATUS_POST_NEXT)->firstOrFail();
        $materializer->markPrepared($used, 4242);

        $dismissed = ContentIdea::query()->where('location_id', $location->id)->where('status', ContentIdea::STATUS_GOOD_IDEA)->firstOrFail();
        $dismissed->forceFill(['status' => ContentIdea::STATUS_DISMISSED, 'dismissed_at' => now()])->save();

        $summary = $materializer->materialize($location, $result, $this->context($location));

        $used->refresh();
        $dismissed->refresh();

        $this->assertSame(ContentIdea::STATUS_USED, $used->status);
        $this->assertSame(4242, (int) $used->prepared_as_post_id);
        $this->assertNotNull($used->used_at);
        $this->assertSame(ContentIdea::STATUS_DISMISSED, $dismissed->status);
        $this->assertSame(0, $summary['created']);
        $this->assertSame(3, ContentIdea::query()->where('location_id', $location->id)->count());
    }

    public function test_a_recently_used_topic_is_not_suggested_again(): void
    {
        [$tenant] = $this->actor();
        $location = $this->location($tenant, 'Dental Clinic Demo Postify');

        ContentIdea::factory()->forLocation($location, 'sunday-brunch-launch')->create([
            'title' => 'Sunday brunch launch',
            'status' => ContentIdea::STATUS_USED,
            'used_at' => now()->subWeek(),
        ]);

        $summary = app(ContentOpportunityMaterializer::class)->materialize($location, ContentOpportunityResult::fromStructured([
            'ideas' => [
                $this->idea('Sunday brunch menu', 'POST_NEXT', 'sunday-brunch-menu'),
                $this->idea('How to prepare for a first dental visit', 'GOOD_IDEA', 'first-visit-preparation'),
            ],
        ], []), $this->context($location));

        $this->assertSame(1, $summary['created']);
        $this->assertSame(0, ContentIdea::query()->where('location_id', $location->id)->where('title', 'Sunday brunch menu')->count());
        $this->assertSame(1, ContentIdea::query()->where('location_id', $location->id)->active()->count());

        $active = ContentIdea::query()->where('location_id', $location->id)->active()->firstOrFail();
        $this->assertSame('How to prepare for a first dental visit', $active->title);
        $this->assertSame(ContentIdea::STATUS_POST_NEXT, $active->status);
    }

    public function test_a_provider_failure_preserves_the_last_good_ideas(): void
    {
        [$tenant] = $this->actor();
        $location = $this->location($tenant, 'Pilot Location');
        $materializer = app(ContentOpportunityMaterializer::class);

        $materializer->materialize($location, ContentOpportunityResult::fromStructured(['ideas' => $this->threeIdeas()], []), $this->context($location));
        $before = ContentIdea::query()->where('location_id', $location->id)->orderBy('idea_key')->pluck('title', 'idea_key')->all();

        $this->mockRouter(null);

        $result = app(ContentOpportunityIntelligenceEngine::class)->analyze($location, true);

        $this->assertTrue($result->hasFailed());
        $this->assertSame('insufficient_balance', $result->failureReason);
        $this->assertSame($before, ContentIdea::query()->where('location_id', $location->id)->orderBy('idea_key')->pluck('title', 'idea_key')->all());
    }

    public function test_unchanged_inputs_skip_the_paid_call_but_an_empty_pool_refreshes(): void
    {
        [$tenant] = $this->actor();
        $location = $this->location($tenant, 'Cache Location');

        $calls = 0;
        $this->mockRouter(['ideas' => $this->threeIdeas()], $calls);

        app(ContentOpportunityMaterializer::class)->materialize(
            $location,
            ContentOpportunityResult::fromStructured(['ideas' => $this->threeIdeas()], []),
            $this->context($location),
        );

        $this->runJob($location);
        $this->assertSame(0, $calls, 'Unchanged inputs must not trigger a paid call.');

        /*
         * A location can legitimately have no active idea left (a brand new
         * location, or retired rows only): that is its own refresh reason, even
         * when the grounded inputs themselves are unchanged.
         */
        ContentIdea::query()->where('location_id', $location->id)->delete();

        $this->runJob($location);
        $this->assertSame(1, $calls, 'An empty active pool must refresh.');
        $this->assertSame(3, ContentIdea::query()->where('location_id', $location->id)->active()->count());
    }

    public function test_content_idea_pool_service_reports_stale_locations_without_a_provider_call(): void
    {
        [$tenant] = $this->actor();
        $location = $this->location($tenant, 'Stale Location');
        $this->mockRouter(null);

        $pool = app(ContentOpportunityPoolService::class);

        $this->assertTrue($pool->enabled());
        $this->assertSame([(int) $location->id], $pool->staleLocationIds($tenant));

        app(ContentOpportunityMaterializer::class)->materialize(
            $location,
            ContentOpportunityResult::fromStructured(['ideas' => $this->threeIdeas()], []),
            $this->context($location),
        );

        $this->assertSame([], $pool->staleLocationIds($tenant));
    }

    public function test_content_ideas_page_renders_the_next_idea_without_a_provider_call(): void
    {
        [$tenant, $user] = $this->actor();
        $location = $this->location($tenant, 'Rooftop Bars NYC');

        ContentIdea::factory()->forLocation($location, 'first-visit-walkthrough')->create([
            'title' => 'Show what a first visit looks like',
            'why_now' => 'New customers are finding you on Google.',
            'status' => ContentIdea::STATUS_POST_NEXT,
        ]);

        $other = $this->location($tenant, 'Berăria Veche');
        ContentIdea::factory()->forLocation($other, 'other-location-idea')->create([
            'title' => 'An idea that belongs to another location',
            'status' => ContentIdea::STATUS_POST_NEXT,
        ]);

        $foreignTenant = $this->createTenant();
        $foreignLocation = $this->location($foreignTenant, 'Foreign Location');
        ContentIdea::factory()->forLocation($foreignLocation, 'foreign-idea')->create([
            'title' => 'A foreign tenant idea',
            'status' => ContentIdea::STATUS_POST_NEXT,
        ]);

        $this->mock(GreplioAiRouter::class, function (MockInterface $mock): void {
            $mock->shouldNotReceive('run');
        });

        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        Livewire::test(ContentIdeas::class)
            ->assertOk()
            ->assertSee('Show what a first visit looks like')
            ->assertSee('Prepare post')
            ->assertSee('Rooftop Bars NYC')
            ->assertSee('Worth preparing')
            ->assertDontSee('A foreign tenant idea');

        $this->assertSame('Content Ideas', ContentIdeas::getNavigationLabel());
        $this->assertSame('Content Ideas', app(ContentIdeas::class)->getTitle());

        $this->get(ContentIdeas::getUrl([], true, 'dashboard', tenant: $tenant))->assertOk();
    }

    public function test_prepared_post_handoff_uses_the_existing_google_posts_workflow(): void
    {
        [$tenant, $user] = $this->actor();
        $location = $this->location($tenant, 'Handoff Location');
        $idea = ContentIdea::factory()->forLocation($location, 'handoff-idea')->create(['status' => ContentIdea::STATUS_POST_NEXT]);

        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        $this->assertStringContainsString('/google-posts/create?content_idea_id='.$idea->id, (string) ContentIdeas::draftUrl($idea));

        $draft = LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'google_post',
            'status' => 'suggested',
            'title' => 'Show what a first visit looks like',
            'suggested_post_text' => 'A short publishable draft prepared for this opportunity.',
            'publish_status' => BundleGooglePostPublisher::STATUS_DRAFT,
            'post_source' => 'content_idea',
            'post_source_record_id' => $idea->id,
        ]);

        app(ContentOpportunityMaterializer::class)->markPrepared($idea, (int) $draft->id);
        $idea->refresh();

        $this->assertSame(ContentIdea::STATUS_USED, $idea->status);
        $this->assertSame((int) $draft->id, (int) $idea->prepared_as_post_id);
        $this->assertStringContainsString('/google-posts/'.$draft->id.'/edit', (string) ContentIdeas::draftUrl($idea));
    }

    public function test_a_linked_draft_without_usable_copy_is_never_reported_as_prepared(): void
    {
        [$tenant, $user] = $this->actor();
        $location = $this->location($tenant, 'Empty Draft Location');

        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        $empty = LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'google_post',
            'status' => 'suggested',
            'title' => 'Back-to-school dental check-ups',
            'suggested_post_text' => null,
            'publish_status' => BundleGooglePostPublisher::STATUS_DRAFT,
        ]);

        $idea = ContentIdea::factory()->forLocation($location, 'empty-draft-idea')->create([
            'status' => ContentIdea::STATUS_POST_NEXT,
            'title' => 'Back-to-school dental check-ups',
            'prepared_as_post_id' => $empty->id,
        ]);

        $state = ContentIdeas::preparedState($idea);

        $this->assertFalse($state->isReadyForYou());
        $this->assertSame('Prepare post', $state->customerLabel()['action']);
        $this->assertStringContainsString('/google-posts/create', (string) ContentIdeas::draftUrl($idea));
    }

    public function test_preparing_a_post_from_a_content_idea_marks_it_used(): void
    {
        [$tenant, $user] = $this->actor();
        $location = $this->location($tenant, 'Composer Location');
        $idea = ContentIdea::factory()->forLocation($location, 'composer-idea')->create([
            'status' => ContentIdea::STATUS_POST_NEXT,
            'title' => 'Show the seasonal menu',
        ]);

        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        Livewire::withQueryParams(['content_idea_id' => $idea->id])
            ->test(CreateGooglePost::class)
            ->assertOk()
            ->fillForm([
                'location_id' => $location->id,
                'post_type' => 'update',
                'language_code' => 'en',
                'suggested_post_text' => 'A short update prepared from a Greplio content idea.',
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $idea->refresh();

        $post = LocationSeoSuggestion::query()
            ->where('location_id', $location->id)
            ->where('suggestion_type', 'google_post')
            ->latest('id')
            ->firstOrFail();

        $this->assertSame(ContentIdea::STATUS_USED, $idea->status);
        $this->assertSame((int) $post->id, (int) $idea->prepared_as_post_id);
        $this->assertNotNull($idea->used_at);
    }

    public function test_rollback_switch_restores_the_legacy_suggestions_navigation(): void
    {
        $this->assertTrue(ContentIdeas::shouldRegisterNavigation());
        $this->assertFalse(LocationSeoSuggestionResource::shouldRegisterNavigation());

        config()->set('services.greplio.content_ideas.enabled', false);

        $this->assertFalse(ContentIdeas::shouldRegisterNavigation());
        $this->assertTrue(LocationSeoSuggestionResource::shouldRegisterNavigation());
        $this->assertFalse(app(ContentOpportunityPoolService::class)->enabled());
    }

    public function test_the_board_groups_locations_into_the_three_customer_states(): void
    {
        [$tenant, $user] = $this->actor();

        $free = $this->location($tenant, 'Free Bar');
        $freeIdea = ContentIdea::factory()->forLocation($free, 'worth-preparing-idea')->create([
            'status' => ContentIdea::STATUS_POST_NEXT,
            'title' => 'A grounded opportunity',
        ]);
        ContentIdea::factory()->forLocation($free, 'more-idea')->create(['status' => ContentIdea::STATUS_GOOD_IDEA, 'title' => 'A second idea']);

        $ready = $this->location($tenant, 'Ready Bar');
        $readyIdea = ContentIdea::factory()->forLocation($ready, 'ready-idea')->create([
            'status' => ContentIdea::STATUS_POST_NEXT,
            'title' => 'An already prepared opportunity',
        ]);
        $draft = LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $ready->id,
            'suggestion_type' => 'google_post',
            'status' => 'suggested',
            'title' => 'An already prepared opportunity',
            'suggested_post_text' => 'A publishable draft that is waiting for a human review.',
            'publish_status' => BundleGooglePostPublisher::STATUS_READY,
            'post_source' => 'content_idea',
            'post_source_record_id' => $readyIdea->id,
        ]);

        $this->location($tenant, 'Quiet Bar');

        ContentIdea::factory()->forLocation($free, 'used-idea')->create(['status' => ContentIdea::STATUS_USED, 'title' => 'An earlier idea']);
        ContentIdea::factory()->forLocation($free, 'retired-idea')->create(['status' => ContentIdea::STATUS_RETIRED, 'title' => 'A retired idea']);

        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        $board = app(ContentIdeas::class)->board();

        $this->assertSame(['Ready Bar'], array_column($board['ready'], 'location'));
        $this->assertSame(['Free Bar'], array_column($board['worth'], 'location'));
        $this->assertSame(['Quiet Bar'], array_column($board['monitoring'], 'location'));
        $this->assertSame('Review draft', $board['ready'][0]['action_label']);
        $this->assertStringContainsString('/google-posts/'.$draft->id.'/edit', (string) $board['ready'][0]['action_url']);
        $this->assertNotEmpty($board['worth'][0]['evidence']);
        $this->assertSame('Prepare post', $board['worth'][0]['action_label']);
        $this->assertSame('A second idea', $board['worth'][0]['more'][0]['title']);

        $earlier = app(ContentIdeas::class)->earlierIdeas();
        $this->assertSame(['An earlier idea'], array_column($earlier, 'title'));
        $this->assertNotContains('A retired idea', array_column($earlier, 'title'), 'retired rows are history only');
    }

    public function test_content_ideas_archive_contains_the_required_review_sections(): void
    {
        [$tenant] = $this->actor();
        $location = $this->location($tenant, 'Archive Location');

        ContentIdea::factory()->forLocation($location, 'archive-post-next')->create([
            'title' => 'Archive check idea',
            'why_now' => 'A real customer signal.',
            'status' => ContentIdea::STATUS_POST_NEXT,
        ]);
        ContentIdea::factory()->forLocation($location, 'archive-used')->create([
            'title' => 'An already used idea',
            'status' => ContentIdea::STATUS_USED,
        ]);

        $label = 'greplio-content-ideas-step29a-test';
        $base = storage_path('app/greplio/content-ideas/'.$label);

        File::deleteDirectory($base);

        $this->artisan('greplio:content-ideas:archive', [
            '--tenant-id' => $tenant->id,
            '--label' => $label,
            '--qa-checks' => '24/24',
        ])->assertSuccessful();

        foreach ([
            'audit.json',
            'prompt.json',
            'secret-scan.json',
            'source-manifest.json',
            'production/ideas.json',
            'production/metrics.json',
            'production/context-packets.json',
            'production/recent-content-comparison.json',
            'production/duplicate-analysis.json',
            'production/unsupported-fact-checks.json',
            'production/ui-browser-qa.json',
        ] as $file) {
            $this->assertFileExists($base.'/'.$file, $file.' is missing from the artifact');
        }

        $audit = json_decode((string) File::get($base.'/audit.json'), true);

        foreach (['current_surfaces', 'current_nav_items', 'current_models', 'current_tables', 'current_generators', 'current_data_sources', 'current_duplication', 'reusable', 'hidden_from_customers'] as $key) {
            $this->assertArrayHasKey($key, $audit, $key.' is missing from the audit');
        }

        $packets = json_decode((string) File::get($base.'/production/context-packets.json'), true);
        $this->assertSame('Archive Location', $packets[0]['location']);
        $this->assertArrayHasKey('facts', $packets[0]);
        $this->assertArrayHasKey('fact_fingerprint', $packets[0]);

        $facts = json_decode((string) File::get($base.'/production/unsupported-fact-checks.json'), true);
        $this->assertArrayHasKey('unsupported_facts', $facts['summary']);
        $this->assertArrayHasKey('rules', $facts);

        $qa = json_decode((string) File::get($base.'/production/ui-browser-qa.json'), true);
        $this->assertSame('24/24', $qa['checks']);

        $secretScan = json_decode((string) File::get($base.'/secret-scan.json'), true);
        $this->assertTrue($secretScan['passed']);

        $this->assertFileExists($base.'.zip');

        File::deleteDirectory($base);
        File::delete($base.'.zip');
    }

    public function test_step34a_forensic_section_reports_the_product_truth_per_visible_idea(): void
    {
        [$tenant] = $this->actor();
        $location = $this->location($tenant, 'Forensic Location');

        ContentIdea::factory()->forLocation($location, 'forensic-post-next')->create([
            'title' => 'Forensic supported idea',
            'why_now' => 'Recent reviews mention the same dish this week.',
            'status' => ContentIdea::STATUS_POST_NEXT,
            'evidence_basis' => [
                ['label' => 'Recent customer reviews', 'detail' => 'A 5-star review mentions the dish.'],
            ],
        ]);
        ContentIdea::factory()->forLocation($location, 'forensic-generic-idea')->create([
            'title' => 'Generic education idea',
            'why_now' => 'No posts are published yet, so this evergreen guide helps.',
            'status' => ContentIdea::STATUS_GOOD_IDEA,
            'evidence_basis' => [
                ['label' => 'Evergreen education', 'detail' => 'General advice.'],
            ],
        ]);
        ContentIdea::factory()->forLocation($location, 'forensic-retired-idea')->create([
            'title' => 'Retired idea that must not appear',
            'status' => ContentIdea::STATUS_RETIRED,
        ]);

        $label = 'greplio-content-ideas-step34a-test';
        $base = storage_path('app/greplio/content-ideas/'.$label);
        File::deleteDirectory($base);

        $this->artisan('greplio:content-ideas:archive', [
            '--tenant-id' => $tenant->id,
            '--label' => $label,
        ])->assertSuccessful();

        foreach ([
            'step34a/truth-table.json',
            'step34a/truth-table.csv',
            'step34a/stale-analysis.json',
            'step34a/google-post-duplication.json',
            'step34a/proposed-content-opportunity-contract.md',
            'step34a/before-after-customer-examples.md',
        ] as $file) {
            $this->assertFileExists($base.'/'.$file, $file.' is missing from the artifact');
        }

        $rows = json_decode((string) File::get($base.'/step34a/truth-table.json'), true);
        $byTitle = collect($rows)->keyBy('IDEA');

        $this->assertCount(2, $rows, 'only currently visible (non-retired) ideas are listed');
        $this->assertArrayNotHasKey('Retired idea that must not appear', $byTitle->all());

        $supported = $byTitle['Forensic supported idea'];
        $this->assertSame('supported', $supported['SUPPORTED_OR_GENERIC']);
        $this->assertSame('review intelligence', $supported['SOURCE_SIGNAL']);
        $this->assertStringContainsString('reviews:', (string) $supported['SOURCE_OBJECT_ID']);
        $this->assertSame('no', $supported['ALREADY_PREPARED']);
        $this->assertSame('Prepare the post, then review and publish it in Google Posts.', $supported['CUSTOMER_ACTION_REQUIRED']);

        $generic = $byTitle['Generic education idea'];
        $this->assertSame('generic', $generic['SUPPORTED_OR_GENERIC']);
        $this->assertStringContainsString('absence of content', (string) $generic['NOTES']);

        $csv = (string) File::get($base.'/step34a/truth-table.csv');
        $this->assertStringStartsWith('"LOCATION","IDEA","WHY_NOW","SOURCE_SIGNAL","SOURCE_OBJECT_ID","EVIDENCE","ALREADY_PREPARED","PREPARED_OBJECT_TYPE","PREPARED_OBJECT_ID","CUSTOMER_ACTION_REQUIRED","DUPLICATES_EXISTING_GOOGLE_POST_WORK","STALE_OR_CURRENT","SUPPORTED_OR_GENERIC"', $csv);

        $stale = json_decode((string) File::get($base.'/step34a/stale-analysis.json'), true);
        $this->assertArrayHasKey('refresh_automation', $stale);
        $this->assertArrayHasKey('locations', $stale);

        $contract = (string) File::get($base.'/step34a/proposed-content-opportunity-contract.md');
        $this->assertStringContainsString('READY FOR YOU', $contract);
        $this->assertStringContainsString('WORTH PREPARING', $contract);
        $this->assertStringContainsString('MONITORING', $contract);

        $after = (string) File::get($base.'/step34a/before-after-customer-examples.md');
        $this->assertStringContainsString('Forensic supported idea', $after);
        $this->assertStringContainsString('WORTH PREPARING', $after);
        $this->assertStringContainsString('MONITORING', $after);

        $scan = json_decode((string) File::get($base.'/secret-scan.json'), true);
        $this->assertTrue($scan['passed']);

        File::deleteDirectory($base);
        File::delete($base.'.zip');
    }

    public function test_content_ideas_archive_download_is_restricted_to_the_tenant_admin(): void
    {
        $this->withExceptionHandling();

        $archivePath = storage_path('app/greplio/content-ideas-test/download.zip');
        File::ensureDirectoryExists(dirname($archivePath));
        File::put($archivePath, "PK\x03\x04 step29a test archive payload");

        config()->set('services.greplio.content_ideas_archive_path', $archivePath);

        $tenant = $this->createTenant();
        $admin = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $admin, TenancyPermissionConstants::ROLE_ADMIN);

        $response = $this->actingAs($admin)->get(route('dashboard.content-ideas-archive.download', $tenant));
        $response->assertOk();
        $response->assertHeader('content-type', 'application/zip');

        $otherTenant = $this->createTenant();
        $otherAdmin = $this->createUser($otherTenant);
        app(TenantPermissionService::class)->assignTenantUserRole($otherTenant, $otherAdmin, TenancyPermissionConstants::ROLE_ADMIN);

        $this->actingAs($otherAdmin)
            ->get(route('dashboard.content-ideas-archive.download', $tenant))
            ->assertForbidden();

        auth()->logout();
        $this->get(route('dashboard.content-ideas-archive.download', $tenant))->assertRedirect();

        config()->set('services.greplio.content_ideas_archive_path', null);
        $this->assertStringContainsString(
            'content-ideas/'.GreplioContentIdeasArchiveCommand::ARCHIVE_LABEL.'.zip',
            ContentIdeasArchiveDownloadController::archivePath(),
        );

        File::deleteDirectory(storage_path('app/greplio/content-ideas-test'));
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

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function location(Tenant $tenant, string $name, array $attributes = []): Location
    {
        $location = Location::factory()->create($attributes + [
            'tenant_id' => $tenant->id,
            'name' => $name,
        ]);

        /*
         * Step 34B — grounded opportunities only. Every test location gets two
         * recent review themes so an evidence-backed idea can pass eligibility.
         */
        foreach ([0, 3] as $daysAgo) {
            Review::factory()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $location->id,
                'rating' => 5,
                'review_text' => 'Friendly staff and a relaxed atmosphere; the same thing guests keep mentioning.',
                'reviewed_at' => now()->subDays($daysAgo),
            ]);
        }

        return $location;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function threeIdeas(): array
    {
        return [
            $this->idea('Show what a first visit looks like', 'POST_NEXT', 'first-visit-walkthrough'),
            $this->idea('What customers mention most often', 'GOOD_IDEA', 'customer-review-themes'),
            $this->idea('A seasonal idea for this month', 'GOOD_IDEA', 'seasonal-idea'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function idea(string $title, string $priority, ?string $key = null): array
    {
        return [
            'idea_key' => $key ?? str($title)->slug()->toString(),
            'title' => $title,
            'why_now' => 'Customers searching right now want to know this.',
            'content_angle' => 'Explain it in plain language with one clear takeaway.',
            'key_points' => ['First point', 'Second point'],
            'suggested_visual' => 'A current photo of the business during normal hours.',
            'evidence_basis' => [['label' => 'Recent customer reviews', 'detail' => 'Two recent reviews mention the same thing.']],
            'freshness' => ContentIdea::FRESHNESS_EVERGREEN,
            'priority' => $priority,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function context(Location $location, ?string $provider = null, ?string $model = null): array
    {
        $facts = app(ContentOpportunityFactsBuilder::class)->build($location);

        return [
            'prompt_version' => ContentOpportunityIntelligenceEngine::PROMPT_VERSION,
            'context_fingerprint' => $facts['fingerprint'],
            'provider' => $provider,
            'model' => $model,
            'facts_context' => $facts,
        ];
    }

    private function runJob(Location $location): void
    {
        $job = new AnalyzeContentOpportunitiesJob((int) $location->id);
        $job->handle(
            app(ContentOpportunityIntelligenceEngine::class),
            app(ContentOpportunityFactsBuilder::class),
        );
    }

    /**
     * @param  array<string, mixed>|null  $structured
     */
    private function mockRouter(?array $structured, ?int &$calls = null): void
    {
        $calls = 0;

        $this->mock(GreplioAiRouter::class, function (MockInterface $mock) use ($structured, &$calls): void {
            $mock->shouldReceive('run')->andReturnUsing(function () use ($structured, &$calls): GreplioAiResult {
                $calls++;

                if ($structured === null) {
                    throw new GreplioAiException(
                        GreplioAiException::CATEGORY_INSUFFICIENT_BALANCE,
                        'AI provider request failed.',
                    );
                }

                return new GreplioAiResult(
                    task: GreplioAiTask::CONTENT_OPPORTUNITY,
                    provider: 'deepseek',
                    model: 'deepseek-v4-pro',
                    protocol: 'responses',
                    content: (string) json_encode($structured),
                    structured: $structured,
                    inputTokens: 1200,
                    outputTokens: 400,
                    latencyMs: 2100.0,
                );
            });
        });
    }

    private function setDashboardTenant(Tenant $tenant): void
    {
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);
    }
}
