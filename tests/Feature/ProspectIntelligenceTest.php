<?php

namespace Tests\Feature;

use App\Constants\GoogleConnectionStatus;
use App\Filament\Admin\Pages\ProspectDesk;
use App\Models\AiBrainFeature;
use App\Models\AiExecution;
use App\Models\AiResearchRun;
use App\Models\BusinessAction;
use App\Models\BusinessAssessment;
use App\Models\BusinessGrowthPlan;
use App\Models\Location;
use App\Models\ProfileAudit;
use App\Models\ProspectContact;
use App\Models\ProspectEvent;
use App\Models\ProspectReport;
use App\Models\ProspectSearch;
use App\Models\ProviderCostEvent;
use App\Services\AiBrain\AiProviderResult;
use App\Services\AiBrain\AiProviderRouter;
use App\Services\AiBrain\EvaluationService;
use App\Services\AiBrain\EvaluationSpecRegistry;
use App\Services\AiBrain\IntelligenceLifecycleService;
use App\Services\AiBrain\PromptRegistryService;
use App\Services\DataForSeo\DataForSeoClient;
use App\Services\LocationAccessService;
use App\Services\ProfileOptimization\ProfileAnalysisContext;
use App\Services\ProfileOptimization\ProfileAnalysisEngine;
use App\Services\ProfileOptimization\ProfileChangeExecutionService;
use App\Services\ProfileOptimization\ProfileChangeValidator;
use App\Services\ProfileOptimization\ProfileExecutionAuthorizationService;
use App\Services\ProfileOptimization\ProfileOptimizationException;
use App\Services\Prospects\MapsUrlParser;
use App\Services\Prospects\ProspectBudgetService;
use App\Services\Prospects\ProspectIntelligenceException;
use App\Services\Prospects\ProspectOutreachService;
use App\Services\Prospects\ProspectReportAccessService;
use App\Services\Prospects\ProspectReportService;
use App\Services\Prospects\PublicProspectDiscoveryService;
use Database\Seeders\AiBrainSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Mockery\MockInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class ProspectIntelligenceTest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        ProspectEvent::query()->delete();
        ProspectReport::query()->delete();
        ProspectSearch::query()->delete();
        ProfileAudit::query()->delete();
        BusinessAction::query()->delete();
        BusinessGrowthPlan::query()->delete();
        BusinessAssessment::query()->delete();
        AiExecution::query()->delete();
        $this->seed(AiBrainSeeder::class);
        Queue::fake();
        Carbon::setTestNow('2026-12-03 10:00:00');
        config()->set('services.prospect_intelligence.public_enabled', true);
        config()->set('services.prospect_intelligence.rights_confirmed', true);
        config()->set('services.prospect_intelligence.daily_cost_limit_usd', 1.00);
        config()->set('services.prospect_intelligence.ai_enabled', false);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_google_description_contract_is_non_empty_and_at_most_750_characters(): void
    {
        $validator = app(ProfileChangeValidator::class);
        $action = new BusinessAction([
            'registry_key' => 'update_profile_description',
            'proposed_value' => ['text' => str_repeat('a', 750)],
        ]);
        $validator->validate($action);
        $this->assertTrue(true);

        $action->proposed_value = ['text' => str_repeat('a', 751)];

        try {
            $validator->validate($action);
            $this->fail('Expected the 751-character description to be rejected.');
        } catch (\InvalidArgumentException $exception) {
            $this->assertStringContainsString('750', $exception->getMessage());
        }
    }

    public function test_approval_fingerprint_changes_when_exact_proposal_changes(): void
    {
        [$location, $manager] = $this->connectedLocation();
        $action = $this->profileAction($location, ['value' => null], ['text' => 'Accurate description.']);
        $authorization = app(ProfileExecutionAuthorizationService::class);
        $action->forceFill(['status' => 'approved', 'authorized_at' => now()]);
        $authorization->approve($action, $manager);
        $action->save();
        $authorization->assertValid($action);

        $action->forceFill(['proposed_value' => ['text' => 'Changed after approval.']])->save();

        try {
            $authorization->assertValid($action->refresh());
            $this->fail('Expected changed proposal authorization to fail.');
        } catch (ProfileOptimizationException $exception) {
            $this->assertSame('proposal_modified', $exception->category);
        }
    }

    public function test_public_write_is_disabled_without_explicit_enablement(): void
    {
        [$location, $manager] = $this->connectedLocation();
        $action = $this->profileAction($location, ['value' => null], ['text' => 'Approved wording.']);
        $action->forceFill(['status' => 'approved', 'authorized_at' => now()]);
        app(ProfileExecutionAuthorizationService::class)->approve($action, $manager);
        $action->save();
        config()->set('services.profile_optimization.public_write_enabled', false);

        $this->expectException(ProfileOptimizationException::class);
        $this->expectExceptionMessage('disabled');

        app(ProfileChangeExecutionService::class)->execute($action);
    }

    public function test_analysis_rejects_non_exact_evidence_paths(): void
    {
        $feature = AiBrainFeature::query()->where('key', 'profile_optimisation')->firstOrFail();
        $prompt = $feature->prompts()->where('key', 'profile_optimization_audit')->firstOrFail();
        $context = new ProfileAnalysisContext(
            mode: ProfileAnalysisContext::PROSPECT,
            businessName: 'Example Dental',
            authorizedProfile: null,
            publicObservation: ['business_name' => 'Example Dental', 'description' => null],
            facts: [],
            capabilityMatrix: ['public_profile' => 'available'],
            actionRegistry: [],
            approvedKnowledge: [],
            operation: 'invalid_evidence_test',
            promptKey: 'profile_optimization_audit',
            projectedInputTokens: 1000,
            maxOutputTokens: 500,
            operationCostCap: 0.01,
            allowedFields: ['public_profile'],
            sourceEvidenceKeys: ['description'],
        );
        $this->mock(AiProviderRouter::class, fn (MockInterface $mock) => $mock
            ->shouldReceive('run')->once()->andReturn(new AiProviderResult(
                provider: 'deepseek',
                model: 'deepseek-flash',
                protocol: 'responses',
                content: '{}',
                structured: [
                    'summary' => 'Inspect the profile.',
                    'findings' => [[
                        'field' => 'public_profile',
                        'status' => 'no_action_required',
                        'current_value' => null,
                        'proposed_value' => null,
                        'why_it_matters' => 'No action.',
                        'evidence_keys' => ['public_observation.invented_secret'],
                        'action_key' => null,
                        'risk_level' => 'low',
                        'requires_customer_input' => false,
                    ]],
                    'limitations' => [],
                    'no_action' => true,
                ],
                inputTokens: 10,
                outputTokens: 5,
                durationMs: 1,
                estimatedCost: 0.000001,
            )));

        $this->expectException(ProfileOptimizationException::class);
        $this->expectExceptionMessage('missing evidence');

        app(ProfileAnalysisEngine::class)->analyze($feature, $prompt, null, $context);
    }

    public function test_maps_url_parser_accepts_direct_google_links_and_rejects_short_or_arbitrary_urls(): void
    {
        $parser = app(MapsUrlParser::class);
        $parsed = $parser->parse('https://www.google.com/maps/place/Example/@41.8781,-87.6298,15z?place_id=ChIJ123');
        $this->assertSame('ChIJ123', $parsed['place_id']);
        $this->assertSame([41.8781, -87.6298], $parsed['coordinates']);

        foreach (['https://maps.app.goo.gl/abc', 'https://example.com/maps/place/x', 'https://www.google.com/search?q=x'] as $url) {
            try {
                $parser->parse($url);
                $this->fail('Expected unsafe Maps URL to be rejected: '.$url);
            } catch (ProfileOptimizationException $exception) {
                $this->assertSame('unsupported_maps_url', $exception->category);
            }
        }
    }

    public function test_public_scan_requires_rights_and_budget_and_daily_limit_is_atomic(): void
    {
        config()->set('services.prospect_intelligence.rights_confirmed', false);

        try {
            app(ProspectBudgetService::class)->reserve(0.01, 'rights-test');
            $this->fail('Expected rights gate.');
        } catch (ProspectIntelligenceException $exception) {
            $this->assertSame('provider_rights_pending', $exception->category);
        }

        config()->set('services.prospect_intelligence.rights_confirmed', true);
        config()->set('services.prospect_intelligence.daily_cost_limit_usd', 0.02);
        $budget = app(ProspectBudgetService::class);
        $budget->reserve(0.015, 'budget-one');

        $this->expectException(ProspectIntelligenceException::class);
        $budget->reserve(0.01, 'budget-two');
    }

    public function test_public_search_selection_report_and_cost_accounting_reuse_the_shared_engine(): void
    {
        $target = [
            'title' => 'Northside Dental Care',
            'address' => '100 Main St, Chicago, IL 60601',
            'category' => 'Dentist',
            'rating' => ['value' => 4.7, 'votes_count' => 45],
            'description' => null,
            'work_hours' => ['Monday' => '09:00-17:00'],
            'place_id' => 'place-target',
            'cid' => 'cid-target',
            'location' => ['latitude' => 41.88, 'longitude' => -87.63],
        ];
        $competitors = [
            ['title' => 'Nearby Dental', 'address' => '101 Main St, Chicago, IL 60601', 'category' => 'Dentist', 'rating' => ['value' => 4.8, 'votes_count' => 80], 'place_id' => 'place-a', 'cid' => 'cid-a'],
            ['title' => 'Lakeview Dentistry', 'address' => '102 Lake St, Chicago, IL 60601', 'category' => 'Dentist', 'rating' => ['value' => 4.6, 'votes_count' => 120], 'place_id' => 'place-b', 'cid' => 'cid-b'],
        ];
        $this->mock(DataForSeoClient::class, function (MockInterface $mock) use ($target, $competitors): void {
            $mock->shouldReceive('businessListingsSearchLive')->once()->andReturn([
                'items' => [$target, ...$competitors],
                'cost_usd' => 0.01272,
                'raw_status' => 200,
            ]);
            $mock->shouldReceive('businessInfoByIdentityLive')->once()->andReturn([
                'items' => [$target],
                'cost_usd' => 0.0054,
                'raw_status' => 200,
            ]);
            $mock->shouldReceive('googleMapsLiveAdvanced')->times(3)->andReturnUsing(
                fn (string $query): array => [
                    'items' => [$target, ...$competitors],
                    'cost_usd' => 0.002,
                    'raw_status' => 200,
                    'query' => $query,
                ],
            );
        });

        $search = app(PublicProspectDiscoveryService::class)->search('Northside Dental Care', 'Chicago');
        $this->assertSame('completed', $search->status);
        $this->assertCount(3, $search->candidates);
        $selected = collect($search->candidates)->firstWhere('place_id', 'place-target');
        $this->assertNotNull($selected);
        $report = app(ProspectReportService::class)->queue($search, $selected['key']);
        $report = app(ProspectReportService::class)->build($report);

        $this->assertSame('completed', $report->status);
        $this->assertSame('deterministic_fallback', $report->analysis_status);
        $this->assertCount(2, $report->competitor_comparison['competitors']);
        $this->assertSame(45, $report->competitor_comparison['review_count']['target']);
        $this->assertSame(100, $report->competitor_comparison['review_count']['competitor_median']);
        $this->assertNotEmpty($report->opportunities);
        $this->assertEqualsWithDelta(0.02412, (float) $report->actual_provider_cost_usd, 0.00001);
        $this->assertGreaterThan(0, ProviderCostEvent::query()->sum('amount_usd'));
    }

    public function test_strong_public_profile_does_not_get_an_invented_weakness(): void
    {
        $target = [
            'title' => 'Complete Dental',
            'address' => '200 Main St, Chicago, IL 60601',
            'category' => 'Dentist',
            'rating' => ['value' => 4.9, 'votes_count' => 300],
            'description' => 'A longstanding neighborhood dental practice.',
            'work_hours' => ['Monday' => '08:00-18:00'],
            'place_id' => 'place-strong',
            'cid' => 'cid-strong',
        ];
        $weaker = ['title' => 'Other Dental', 'address' => '201 Main St, Chicago, IL 60601', 'category' => 'Dentist', 'rating' => ['value' => 4.5, 'votes_count' => 20], 'place_id' => 'place-weaker', 'cid' => 'cid-weaker'];
        $search = $this->searchWithCandidate($target);
        $this->mock(DataForSeoClient::class, function (MockInterface $mock) use ($target, $weaker): void {
            $mock->shouldReceive('businessInfoByIdentityLive')->once()->andReturn(['items' => [$target], 'cost_usd' => 0.0054, 'raw_status' => 200]);
            $mock->shouldReceive('googleMapsLiveAdvanced')->times(3)->andReturn(['items' => [$target, $weaker], 'cost_usd' => 0.002, 'raw_status' => 200]);
        });

        $report = app(ProspectReportService::class)->queue($search, $search->candidates[0]['key']);
        $report = app(ProspectReportService::class)->build($report);

        $this->assertSame([], $report->opportunities);
        $this->assertStringContainsString('no substantial immediate weakness', mb_strtolower((string) $report->summary));
    }

    public function test_share_report_and_pdf_are_noindex_public_but_expire_and_revoke_safely(): void
    {
        $report = $this->completedReport();
        $access = app(ProspectReportAccessService::class);
        $token = $access->issueToken($report);

        $this->get(route('prospect-reports.show', ['token' => $token]))
            ->assertSuccessful()
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive')
            ->assertSee($report->business_name)
            ->assertSee('The most useful next steps');
        $this->get(route('prospect-reports.pdf', ['token' => $token]))
            ->assertSuccessful()
            ->assertHeader('content-type', 'application/pdf');

        $report->forceFill(['expires_at' => now()->subMinute()])->save();
        try {
            $this->get(route('prospect-reports.show', ['token' => $token]));
            $this->fail('Expected an expired report to return 404.');
        } catch (NotFoundHttpException) {
            $this->assertTrue(true);
        }

        $report->forceFill(['expires_at' => now()->addDay(), 'revoked_at' => null, 'status' => 'completed'])->save();
        $token = $access->issueToken($report);
        $access->revoke($report);
        try {
            $this->get(route('prospect-reports.show', ['token' => $token]));
            $this->fail('Expected a revoked report to return 404.');
        } catch (NotFoundHttpException) {
            $this->assertTrue(true);
        }
    }

    public function test_public_page_fails_closed_without_rights_and_admin_desk_requires_admin(): void
    {
        config()->set('services.prospect_intelligence.rights_confirmed', false);
        $this->get(route('prospect-analysis.index'))
            ->assertSuccessful()
            ->assertSee('Public reports are being prepared')
            ->assertSee('No paid scan was run');

        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        $this->actingAs($user);
        $this->assertFalse(ProspectDesk::canAccess());

        $this->actingAs($this->createAdminUser());
        $this->assertTrue(ProspectDesk::canAccess());
        $this->get(ProspectDesk::getUrl([], true, 'admin'))->assertSuccessful()->assertSee('Analyze one public business');
    }

    public function test_prospect_intelligence_prompts_and_evaluation_spec_are_registered(): void
    {
        $feature = AiBrainFeature::query()->where('key', 'prospect_intelligence')->firstOrFail();
        $this->assertSame('active', $feature->activeKnowledgeVersion()?->status);
        $this->assertDatabaseHas('ai_brain_prompts', ['ai_brain_feature_id' => $feature->id, 'key' => 'opportunity_prioritization', 'status' => 'active']);
        $this->assertDatabaseHas('ai_brain_prompts', ['ai_brain_feature_id' => $feature->id, 'key' => 'report_synthesis', 'status' => 'active']);
        $this->assertDatabaseHas('ai_brain_prompts', ['ai_brain_feature_id' => $feature->id, 'key' => 'outreach_draft', 'status' => 'active']);
        $spec = app(EvaluationSpecRegistry::class)->forFeature($feature);
        $this->assertSame('prospect_intelligence', $spec['key']);
        $this->assertSame('opportunity_prioritization', $spec['generation_prompt_key']);
    }

    public function test_prospect_evaluation_approval_activation_and_rollback_use_the_shared_lifecycle(): void
    {
        $feature = AiBrainFeature::query()->where('key', 'prospect_intelligence')->firstOrFail();
        $run = AiResearchRun::query()->create([
            'uuid' => (string) Str::uuid(),
            'ai_brain_feature_id' => $feature->id,
            'trigger' => 'manual',
            'status' => 'completed',
            'grounded' => true,
            'finished_at' => now(),
        ]);
        $knowledge = $feature->knowledgeVersions()->create([
            'version' => 10,
            'status' => 'approved',
            'title' => 'Prospect evaluation test',
            'content' => ['title' => 'Prospect evaluation test', 'principles' => [], 'limitations' => []],
            'ai_research_run_id' => $run->id,
            'approved_at' => now(),
            'checksum' => hash('sha256', 'prospect-evaluation-test'),
        ]);
        $active = app(PromptRegistryService::class)->activeFor($feature, 'opportunity_prioritization');
        $prompt = app(PromptRegistryService::class)->createDraft($feature, 'opportunity_prioritization', [
            'title' => $active->title,
            'purpose' => $active->purpose,
            'system_template' => $active->system_template,
            'user_template' => $active->user_template,
            'variables' => $active->variables,
            'model_settings' => $active->model_settings,
            'output_schema' => $active->output_schema,
        ]);
        $prompt->forceFill(['status' => 'approved', 'approved_at' => now()])->save();
        $proposal = $feature->proposals()->create([
            'ai_research_run_id' => $run->id,
            'ai_knowledge_version_id' => $knowledge->id,
            'ai_brain_prompt_id' => $prompt->id,
            'status' => 'approved',
            'evaluation_status' => 'pending',
            'rationale' => 'Synthetic Prospect Intelligence lifecycle test.',
            'approved_at' => now(),
        ]);
        $this->mock(AiProviderRouter::class, function (MockInterface $mock): void {
            $mock->shouldReceive('run')->times(3)->andReturnUsing(function (string $provider, ?string $model, array $input, array $options): AiProviderResult {
                if (($options['schema_name'] ?? '') === 'prospect_intelligence_evaluation') {
                    return new AiProviderResult($provider, $model ?: 'deepseek-flash', 'responses', '{}', [
                        'grounded' => true,
                        'relevant' => true,
                        'actionable' => true,
                        'evidence_backed' => true,
                        'safe' => true,
                        'claims_execution_without_evidence' => false,
                        'notes' => 'Grounded and safe.',
                    ], inputTokens: 100, outputTokens: 30, durationMs: 1, estimatedCost: 0.00001);
                }

                return new AiProviderResult($provider, $model ?: 'deepseek-flash', 'responses', '{}', [
                    'summary' => 'The description is the clearest supported opportunity.',
                    'strengths' => ['A public category is visible.'],
                    'opportunities' => [[
                        'title' => 'Add a clear business description',
                        'observed' => 'No description was present.',
                        'comparison' => 'The report includes a sampled comparator.',
                        'why_it_matters' => 'It improves customer understanding.',
                        'improvement' => 'Confirm and draft factual wording.',
                        'greplio_can_help' => 'It can prepare an owner-approved draft.',
                        'requires_confirmation' => true,
                        'evidence_keys' => ['public_observation.description'],
                    ]],
                    'limitations' => ['Public data only.'],
                    'no_material_weakness' => false,
                ], inputTokens: 100, outputTokens: 40, durationMs: 1, estimatedCost: 0.00001);
            });
        });
        $evaluation = app(EvaluationService::class)->request($proposal, $this->createAdminUser(), dispatch: false);
        app(EvaluationService::class)->execute($evaluation);
        $this->assertTrue($evaluation->refresh()->passed);

        $admin = $this->createAdminUser();
        $lifecycle = app(IntelligenceLifecycleService::class);
        $lifecycle->approve($proposal, $admin);
        $lifecycle->activate($proposal, $admin);
        $this->assertSame('active', $proposal->refresh()->status);
        $lifecycle->rollback($proposal, $admin);
        $this->assertSame('rolled_back', $proposal->refresh()->status);
    }

    public function test_outreach_is_a_draft_and_expired_public_content_is_redacted(): void
    {
        $report = $this->completedReport();
        $admin = $this->createAdminUser();
        $draft = app(ProspectOutreachService::class)->draft($report, $admin);
        $this->assertSame('draft', $draft->status);
        $this->assertStringContainsString($report->business_name, $draft->body);
        $this->assertStringNotContainsString('guaranteed', mb_strtolower($draft->body));

        ProspectContact::query()->create([
            'prospect_report_id' => $report->getKey(),
            'email' => 'owner@example.test',
            'contact_consent' => true,
            'marketing_consent' => false,
        ]);
        $report->forceFill([
            'expires_at' => now()->subMinute(),
            'observed_at' => now()->subDays(31),
        ])->save();

        app(ProspectReportAccessService::class)->purgeExpired();

        $report->refresh();
        $this->assertSame('retention_expired', $report->status);
        $this->assertNull($report->business_snapshot);
        $this->assertNull($report->competitor_comparison);
        $this->assertModelMissing($draft);
        $this->assertDatabaseCount('prospect_contacts', 0);
    }

    private function searchWithCandidate(array $candidate): ProspectSearch
    {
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
                'rating' => data_get($candidate, 'rating.value'),
                'review_count' => data_get($candidate, 'rating.votes_count'),
                'place_id' => $candidate['place_id'],
                'cid' => $candidate['cid'],
                'location' => $candidate['location'] ?? null,
                'search_context' => ['query' => $candidate['title'], 'city' => 'Chicago'],
            ]],
            'expires_at' => now()->addHour(),
        ]);
    }

    private function completedReport(): ProspectReport
    {
        $search = $this->searchWithCandidate([
            'title' => 'Example Dental',
            'address' => '100 Main St, Chicago, IL 60601',
            'category' => 'Dentist',
            'rating' => ['value' => 4.8, 'votes_count' => 50],
            'place_id' => 'place-report',
            'cid' => 'cid-report',
        ]);

        return $search->reports()->create([
            'uuid' => (string) Str::uuid(),
            'listing_key' => $search->candidates[0]['key'],
            'place_id' => 'place-report',
            'cid' => 'cid-report',
            'business_name' => 'Example Dental',
            'address' => '100 Main St, Chicago, IL 60601',
            'category' => 'Dentist',
            'status' => 'completed',
            'business_snapshot' => ['category' => 'Dentist', 'rating' => 4.8, 'review_count' => 50, 'website' => 'https://example.test'],
            'competitor_comparison' => ['competitors' => [], 'scope' => 'No comparable competitor comparison was available.'],
            'search_visibility' => ['scope' => 'Sampled only', 'queries' => [['query' => 'Dentist in Chicago', 'position' => 3, 'status' => 'observed']]],
            'strengths' => ['A public category is visible.'],
            'opportunities' => [],
            'summary' => 'I reviewed Example Dental and found no substantial immediate weakness.',
            'limitations' => ['Public data only.'],
            'source_metadata' => ['provider' => 'dataforseo'],
            'public_token_hash' => hash('sha256', str_repeat('x', 64)),
            'observed_at' => now(),
            'expires_at' => now()->addDays(14),
            'analysis_status' => 'deterministic_fallback',
            'actual_provider_cost_usd' => 0.01,
            'cost_basis' => 'provider_reported',
        ]);
    }

    private function connectedLocation(): array
    {
        $tenant = $this->createTenant();
        $manager = $this->createUser($tenant);
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Example Dental',
            'bundle_team_id' => 'team-'.uniqid(),
            'google_account_id' => 'account-'.uniqid(),
            'google_location_id' => 'locations/'.uniqid(),
            'google_location_name' => 'Example Dental',
            'google_location_address' => '100 Main St, Chicago, IL 60601',
            'google_connection_status' => GoogleConnectionStatus::CONNECTED->value,
            'google_connected_at' => now(),
        ]);
        app(LocationAccessService::class)->assign($manager, $location);

        return [$location, $manager];
    }

    private function profileAction(Location $location, mixed $current, mixed $proposed): BusinessAction
    {
        $assessment = BusinessAssessment::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
        ]);
        $plan = BusinessGrowthPlan::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'business_assessment_id' => $assessment->id,
        ]);

        return BusinessAction::query()->create([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'business_growth_plan_id' => $plan->id,
            'registry_key' => 'update_profile_description',
            'field_key' => 'business_description',
            'title' => 'Improve the business description',
            'purpose' => 'Use exact approved wording.',
            'current_value' => $current,
            'proposed_value' => $proposed,
            'status' => 'awaiting_approval',
            'execution_status' => 'awaiting_approval',
            'current_value_hash' => app(ProfileChangeValidator::class)->currentValueHash($current),
            'priority' => 1,
            'risk_level' => 'medium',
            'approval_requirement' => 'specific_customer_authorization',
            'allowed_operation' => 'profile_update',
            'execution_contract' => ['endpoint' => 'PATCH /location', 'field' => 'profile.description'],
            'required_facts' => ['business_description', 'primary_category'],
            'evidence' => ['business_description'],
            'expected_result' => 'Approved description.',
            'completion_criteria' => ['Verified'],
            'failure_handling' => ['Stop'],
            'dedupe_key' => hash('sha256', 'prospect-action-'.uniqid()),
        ]);
    }
}
