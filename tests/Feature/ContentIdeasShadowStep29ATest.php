<?php

namespace Tests\Feature;

use App\Constants\GreplioAiTask;
use App\Constants\TenancyPermissionConstants;
use App\Models\ContentIdea;
use App\Models\Location;
use App\Models\LocationSeoEventOpportunity;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\Ai\GreplioAiException;
use App\Services\Greplio\Ai\GreplioAiResult;
use App\Services\Greplio\Ai\GreplioAiRouter;
use App\Services\Greplio\ContentIdeas\ContentOpportunityFactsBuilder;
use App\Services\Greplio\ContentIdeas\ContentOpportunityIntelligenceEngine;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Mockery\MockInterface;
use ZipArchive;

/**
 * Step 29A — shadow Content Strategist.
 *
 * These tests prove the vNext engine can be inspected safely: grounded context,
 * no customer-pool writes, fingerprint-stable re-runs, last-good preservation
 * and the complete forensic artifact. No external provider call is made:
 * HTTP is faked and the AI router is mocked.
 */
class ContentIdeasShadowStep29ATest extends FeatureTest
{
    /** @var array<int, string> */
    private array $labels = [];

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Http::fake();
    }

    protected function tearDown(): void
    {
        foreach ($this->labels as $label) {
            $base = storage_path('app/greplio/content-ideas/'.$label);
            File::deleteDirectory($base);
            File::delete($base.'.zip');
        }

        $this->labels = [];

        parent::tearDown();
    }

    public function test_only_real_dated_upcoming_local_events_reach_the_context_packet(): void
    {
        [$tenant] = $this->actor();
        $location = $this->location($tenant);

        LocationSeoEventOpportunity::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'title' => 'Upcoming seasonal content prompt',
            'parsed_event_start_date' => null,
            'default_queue_visible' => true,
        ]);
        LocationSeoEventOpportunity::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'title' => 'Local weekend planning content',
            'parsed_event_start_date' => now()->addDays(3)->toDateString(),
            'default_queue_visible' => true,
        ]);
        LocationSeoEventOpportunity::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'title' => 'Iasi Autumn Street Market',
            'parsed_event_start_date' => now()->addDays(9)->toDateString(),
            'city' => 'Iași',
            'source_domain' => 'onevent.ro',
            'default_queue_visible' => true,
        ]);
        LocationSeoEventOpportunity::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'title' => 'Already finished festival',
            'parsed_event_start_date' => now()->subDays(4)->toDateString(),
            'source_domain' => 'onevent.ro',
            'default_queue_visible' => true,
        ]);

        $facts = app(ContentOpportunityFactsBuilder::class)->build($location);

        $this->assertSame(ContentOpportunityIntelligenceEngine::PROMPT_VERSION, ContentOpportunityFactsBuilder::PROMPT_VERSION);
        $this->assertSame(
            ['Iasi Autumn Street Market'],
            array_column($facts['facts']['local_events'], 'title'),
        );
    }

    public function test_the_strategist_prompt_allows_evergreen_education_and_bans_filler_subjects(): void
    {
        $contract = app(ContentOpportunityIntelligenceEngine::class)->promptForArtifact();
        $prompt = (string) $contract['system'];

        $this->assertStringContainsString('Evergreen education', $prompt);
        $this->assertStringContainsString('Never make the address, opening hours', $prompt);
        $this->assertStringContainsString('Never use fear', $prompt);
        $this->assertArrayHasKey('configured_provider', $contract['provider_routing']);
        $this->assertSame(config('services.greplio.ai_manager.provider'), $contract['provider_routing']['configured_provider']);
    }

    public function test_the_shadow_run_writes_the_customer_invisible_artifact_without_touching_the_pool(): void
    {
        [$tenant] = $this->actor();
        $location = $this->location($tenant, 'Shadow Location');

        ContentIdea::factory()->forLocation($location, 'existing-post-next')->create([
            'title' => 'The idea the customer already sees',
            'status' => ContentIdea::STATUS_POST_NEXT,
        ]);

        $calls = 0;
        $this->mockRouter($this->structuredIdeas(), $calls);

        $label = $this->label('shadow');
        $base = storage_path('app/greplio/content-ideas/'.$label);

        $this->artisan('greplio:content-ideas:shadow', [
            '--tenant-id' => $tenant->id,
            '--label' => $label,
        ])->assertSuccessful();

        $this->assertSame(1, $calls);

        foreach ([
            'context/location-'.$location->id.'-shadow-location.json',
            'prompt/role.md',
            'prompt/prompt.txt',
            'prompt/output-schema.json',
            'vnext/raw-outputs.json',
            'vnext/parsed-opportunities.json',
            'vnext/opportunities-by-location.md',
            'vnext/metrics.json',
            'analysis/grounding-audit.md',
            'analysis/repetition-audit.md',
            'analysis/current-vs-vnext.md',
            'analysis/lifecycle-post-linkage-audit.md',
            'analysis/proposed-kiss-ux-contract.md',
        ] as $file) {
            $this->assertFileExists($base.'/'.$file, $file.' is missing from the shadow artifact');
        }

        // The customer pool is untouched: the shadow run is inspection only.
        $this->assertSame(1, ContentIdea::query()->where('location_id', $location->id)->count());
        $this->assertSame(1, ContentIdea::query()->where('location_id', $location->id)->where('status', ContentIdea::STATUS_POST_NEXT)->count());

        $metrics = $this->readJson($base.'/vnext/metrics.json');
        $this->assertSame(1, $metrics['ai_calls']);
        $this->assertSame(1, $metrics['locations_analyzed']);
        $this->assertSame(1, $metrics['post_next_count']);
        $this->assertSame(2700, $metrics['tokens_total']);
        $this->assertSame(0, $metrics['provider_failures']);
        $this->assertArrayHasKey('Evergreen education', $metrics['evidence_source_distribution']);

        $packet = $this->readJson($base.'/context/location-'.$location->id.'-shadow-location.json');
        $this->assertSame(ContentOpportunityIntelligenceEngine::PROMPT_VERSION, $packet['prompt_version']);
        $this->assertNotEmpty($packet['context_fingerprint']);

        $raw = $this->readJson($base.'/vnext/raw-outputs.json');
        $this->assertIsArray($raw['locations'][0]['raw_structured_output']);
    }

    public function test_an_unchanged_context_reuses_the_shadow_run_instead_of_paying_again(): void
    {
        [$tenant] = $this->actor();
        $this->location($tenant, 'Reuse Location');

        $calls = 0;
        $this->mockRouter($this->structuredIdeas(), $calls);

        $label = $this->label('reuse');
        $options = ['--tenant-id' => $tenant->id, '--label' => $label];

        $this->artisan('greplio:content-ideas:shadow', $options)->assertSuccessful();
        $this->artisan('greplio:content-ideas:shadow', $options)->assertSuccessful();

        $this->assertSame(1, $calls);

        $metrics = $this->readJson(storage_path('app/greplio/content-ideas/'.$label.'/vnext/metrics.json'));
        $this->assertSame(0, $metrics['ai_calls_this_run']);
        $this->assertSame(1, $metrics['ai_calls']);
        $this->assertSame(1, $metrics['reused_runs_without_paid_call']);

        // A forced refresh is an explicit, deliberate paid run.
        $this->artisan('greplio:content-ideas:shadow', $options + ['--refresh' => true])->assertSuccessful();
        $this->assertSame(2, $calls);
    }

    public function test_a_provider_failure_keeps_the_last_good_shadow_result(): void
    {
        [$tenant] = $this->actor();
        $this->location($tenant, 'Failure Location');

        $calls = 0;
        $this->mockRouter($this->structuredIdeas(), $calls);

        $label = $this->label('failure');
        $options = ['--tenant-id' => $tenant->id, '--label' => $label];

        $this->artisan('greplio:content-ideas:shadow', $options)->assertSuccessful();

        $before = $this->readJson(storage_path('app/greplio/content-ideas/'.$label.'/vnext/parsed-opportunities.json'));

        $this->mockRouter(null, $calls);
        $this->artisan('greplio:content-ideas:shadow', $options + ['--refresh' => true])->assertSuccessful();

        $after = $this->readJson(storage_path('app/greplio/content-ideas/'.$label.'/vnext/parsed-opportunities.json'));
        $metrics = $this->readJson(storage_path('app/greplio/content-ideas/'.$label.'/vnext/metrics.json'));

        $this->assertSame($before['locations'][0]['opportunities'], $after['locations'][0]['opportunities']);
        $this->assertSame(1, $metrics['provider_failures']);
        // No successful paid run produced the stored set on this refresh.
        $this->assertSame(0, $metrics['ai_calls_this_run']);
        $this->assertSame(0, $metrics['ai_calls']);
        $this->assertTrue($metrics['failures'][0]['kept_previous_result']);
    }

    public function test_the_archive_ships_the_requested_layout_with_manifest_and_checksums(): void
    {
        [$tenant] = $this->actor();
        $location = $this->location($tenant, 'Artifact Location');

        $calls = 0;
        $this->mockRouter($this->structuredIdeas(), $calls);

        $label = $this->label('artifact');
        $base = storage_path('app/greplio/content-ideas/'.$label);

        $this->artisan('greplio:content-ideas:shadow', [
            '--tenant-id' => $tenant->id,
            '--label' => $label,
        ])->assertSuccessful();

        $this->artisan('greplio:content-ideas:archive', [
            '--tenant-id' => $tenant->id,
            '--label' => $label,
            '--qa-checks' => '24/24',
        ])->assertSuccessful();

        foreach ([
            'README.md',
            'MANIFEST.json',
            'SHA256SUMS',
            'current/current-surfaces.md',
            'current/current-ideas.json',
            'current/current-system-map.md',
            'context/location-'.$location->id.'-artifact-location.json',
            'prompt/role.md',
            'prompt/prompt.txt',
            'prompt/output-schema.json',
            'vnext/raw-outputs.json',
            'vnext/parsed-opportunities.json',
            'vnext/opportunities-by-location.md',
            'analysis/grounding-audit.md',
            'analysis/repetition-audit.md',
            'analysis/current-vs-vnext.md',
            'analysis/lifecycle-post-linkage-audit.md',
            'analysis/proposed-kiss-ux-contract.md',
        ] as $file) {
            $this->assertFileExists($base.'/'.$file, $file.' is missing from the archive');
        }

        $manifest = $this->readJson($base.'/MANIFEST.json');
        $this->assertSame($label, $manifest['label']);
        $this->assertSame(ContentOpportunityIntelligenceEngine::PROMPT_VERSION, $manifest['prompt_version']);
        $this->assertArrayHasKey('analysis/grounding-audit.md', $manifest['files']);
        $this->assertSame(
            hash_file('sha256', $base.'/vnext/parsed-opportunities.json'),
            $manifest['files']['vnext/parsed-opportunities.json']['sha256'],
        );
        $this->assertSame(1, $manifest['shadow_run']['ai_calls']);

        // The manifest and checksums must stay self-consistent.
        foreach (explode("\n", trim((string) File::get($base.'/SHA256SUMS'))) as $line) {
            [$hash, $relative] = explode('  ', $line, 2);
            $this->assertSame($hash, hash_file('sha256', $base.'/'.$relative), $relative.' checksum mismatch');
        }

        $this->assertTrue($this->readJson($base.'/secret-scan.json')['passed']);
        $this->assertTrue($this->readJson($base.'/production/unsupported-fact-checks.json')['summary']['unsupported_facts'] === 0);

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($base.'.zip') === true);
        $this->assertNotFalse($zip->locateName($label.'/MANIFEST.json'));
        $this->assertNotFalse($zip->locateName($label.'/analysis/current-vs-vnext.md'));
        $zip->close();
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

    private function location(Tenant $tenant, string $name = 'Dental Clinic Demo Postify'): Location
    {
        return Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => $name,
        ]);
    }

    private function label(string $suffix): string
    {
        $label = 'greplio-content-ideas-step29a-shadow-'.$suffix;
        $this->labels[] = $label;

        return $label;
    }

    /**
     * @return array<string, mixed>
     */
    private function structuredIdeas(): array
    {
        return [
            'ideas' => [
                [
                    'idea_key' => 'why-gums-bleed',
                    'title' => 'Why gums can bleed even when a tooth does not hurt',
                    'why_now' => 'A question patients ask most often at a check-up.',
                    'content_angle' => 'Explain the most common everyday reasons gums bleed and when to ask a dentist.',
                    'key_points' => [
                        'Bleeding often comes from plaque along the gum line, not from a painful tooth.',
                        'Gentle daily cleaning matters more than brushing harder.',
                        'Sudden or lasting bleeding is worth a professional check.',
                    ],
                    'suggested_visual' => 'Close-up of a toothbrush and toothpaste in a clean bathroom setting.',
                    'evidence_basis' => [['label' => 'Evergreen education', 'detail' => 'General dental guidance']],
                    'freshness' => ContentIdea::FRESHNESS_EVERGREEN,
                    'priority' => 'POST_NEXT',
                ],
                [
                    'idea_key' => 'what-a-check-up-covers',
                    'title' => 'What actually happens during a routine dental check-up',
                    'why_now' => 'First visits are easier when patients know what to expect.',
                    'content_angle' => 'Walk through a normal check-up step by step in plain language.',
                    'key_points' => [
                        'A check-up is mostly looking, measuring and asking.',
                        'You can ask for a pause at any point.',
                    ],
                    'suggested_visual' => 'A simple photo of the clinic reception area.',
                    'evidence_basis' => [['label' => 'Evergreen education', 'detail' => 'General dental guidance']],
                    'freshness' => ContentIdea::FRESHNESS_EVERGREEN,
                    'priority' => 'GOOD_IDEA',
                ],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>|null  $structured
     */
    private function mockRouter(?array $structured, int &$calls): void
    {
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
                    inputTokens: 2300,
                    outputTokens: 400,
                    latencyMs: 2400.0,
                );
            });
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function readJson(string $path): array
    {
        $decoded = json_decode((string) File::get($path), true);

        $this->assertIsArray($decoded, $path.' is not valid JSON');

        return $decoded;
    }
}
