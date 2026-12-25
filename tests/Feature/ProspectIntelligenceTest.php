<?php

namespace Tests\Feature;

use App\Constants\GoogleConnectionStatus;
use App\Filament\Admin\Pages\ProspectDesk;
use App\Filament\Admin\Pages\ProspectIntelligenceSettings;
use App\Livewire\PublicProspectAnalysis;
use App\Models\AiBrainFeature;
use App\Models\AiCostReservation;
use App\Models\AiEvaluation;
use App\Models\AiExecution;
use App\Models\AiResearchRun;
use App\Models\BusinessAction;
use App\Models\BusinessAssessment;
use App\Models\BusinessGrowthPlan;
use App\Models\Config;
use App\Models\Location;
use App\Models\ProfileAudit;
use App\Models\ProspectAdminAudit;
use App\Models\ProspectBudgetReservation;
use App\Models\ProspectContact;
use App\Models\ProspectEvent;
use App\Models\ProspectReport;
use App\Models\ProspectSearch;
use App\Models\ProspectUsageDay;
use App\Models\ProviderCostEvent;
use App\Services\AiBrain\AiBrainException;
use App\Services\AiBrain\AiProviderResult;
use App\Services\AiBrain\AiProviderRouter;
use App\Services\AiBrain\BudgetGuard;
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
use App\Services\Prospects\GeographicRankingScanService;
use App\Services\Prospects\KeywordIntelligenceService;
use App\Services\Prospects\MapsUrlParser;
use App\Services\Prospects\ProspectBudgetService;
use App\Services\Prospects\ProspectIntelligenceException;
use App\Services\Prospects\ProspectOutreachService;
use App\Services\Prospects\ProspectProviderCheckpointService;
use App\Services\Prospects\ProspectReportAccessService;
use App\Services\Prospects\ProspectReportPdf;
use App\Services\Prospects\ProspectReportPresentation;
use App\Services\Prospects\ProspectReportService;
use App\Services\Prospects\ProspectSettingsService;
use App\Services\Prospects\PublicProspectDiscoveryService;
use Database\Seeders\AiBrainSeeder;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Mockery\MockInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class ProspectIntelligenceTest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        ProspectEvent::query()->delete();
        ProspectAdminAudit::query()->delete();
        ProspectBudgetReservation::query()->delete();
        ProspectUsageDay::query()->delete();
        ProspectReport::query()->delete();
        ProspectSearch::query()->delete();
        Config::query()->where('key', 'like', 'services.prospect_intelligence.%')->delete();
        AiCostReservation::query()->delete();
        AiResearchRun::query()->delete();
        AiEvaluation::query()->delete();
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
        config()->set('services.prospect_intelligence.total_cost_limit_usd', 1.00);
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
            operationCostCap: 1.00,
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

        $result = app(ProfileAnalysisEngine::class)->analyze($feature, $prompt, null, $context);

        $this->assertSame([], $result->output['findings']);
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

    public function test_total_budget_and_dev_access_code_fail_closed(): void
    {
        config()->set('services.prospect_intelligence.daily_cost_limit_usd', 0.20);
        config()->set('services.prospect_intelligence.total_cost_limit_usd', 0.02);
        config()->set('services.prospect_intelligence.access_mode', 'dev_code');
        config()->set('services.prospect_intelligence.access_code', 'phase-five-b-dev');
        $budget = app(ProspectBudgetService::class);
        $budget->reserve(0.015, 'total-budget-one');

        try {
            $budget->reserve(0.01, 'total-budget-two');
            $this->fail('Expected the total budget to block the second call.');
        } catch (ProspectIntelligenceException $exception) {
            $this->assertSame('total_budget_exceeded', $exception->category);
        }

        $this->get(route('prospect-analysis.index'))->assertRedirect(route('prospect-access.show', [
            'intended' => route('prospect-analysis.index'),
        ]));
        $this->post(route('prospect-access.store', ['intended' => route('prospect-analysis.index')]), [
            'code' => 'phase-five-b-dev',
        ])->assertRedirect(route('prospect-analysis.index'));
        $this->withSession(['prospect_dev_access' => true])
            ->get(route('prospect-analysis.index'))
            ->assertSuccessful();
    }

    public function test_shared_testing_day_caps_public_internal_and_ai_reservations(): void
    {
        config()->set('profile_audit.shared_test_budget', true);
        config()->set('profile_audit.internal_benchmark.enabled', true);
        config()->set('services.prospect_intelligence.daily_cost_limit_usd', 100000);
        config()->set('services.prospect_intelligence.total_cost_limit_usd', 56);
        $budget = app(ProspectBudgetService::class);
        $budget->reserve(60, 'shared-public');
        $budget->settle('shared-public', 59.50);
        $budget->reserve(40.50, 'shared-internal', internalValidation: true);
        $this->assertSame(40.50, $budget->reserve(40.50, 'shared-internal', internalValidation: true));

        try {
            $budget->reserve(0.01, 'daily-overflow');
            $this->fail('The shared daily limit must block the next public reservation.');
        } catch (ProspectIntelligenceException $exception) {
            $this->assertSame('budget_exceeded', $exception->category);
        }

        try {
            app(BudgetGuard::class)->assertWithinGlobalBudget(0.01);
            $this->fail('AI must also respect the same daily ceiling.');
        } catch (AiBrainException $exception) {
            $this->assertSame('budget_exceeded', $exception->category);
        }

        Carbon::setTestNow('2026-12-04 10:00:00');
        $this->assertSame(100.0, $budget->reserve(100, 'next-day'));
    }

    public function test_public_and_internal_budget_limits_are_isolated(): void
    {
        config()->set('profile_audit.internal_benchmark.enabled', true);
        $budget = app(ProspectBudgetService::class);

        config()->set('services.prospect_intelligence.daily_cost_limit_usd', 1.00);
        config()->set('services.prospect_intelligence.total_cost_limit_usd', 1.00);
        config()->set('profile_audit.internal_benchmark.daily_limit_usd', 0.01);
        config()->set('profile_audit.internal_benchmark.authorized_total_usd', 0.01);

        $budget->reserve(0.01, 'internal-full', internalValidation: true);
        $budget->reserve(1.00, 'public-unaffected-by-internal');

        ProspectBudgetReservation::query()->delete();
        ProspectUsageDay::query()->delete();

        config()->set('services.prospect_intelligence.daily_cost_limit_usd', 0.01);
        config()->set('services.prospect_intelligence.total_cost_limit_usd', 0.01);
        config()->set('profile_audit.internal_benchmark.daily_limit_usd', 1.00);
        config()->set('profile_audit.internal_benchmark.authorized_total_usd', 1.00);

        $budget->reserve(0.01, 'public-full');
        $budget->reserve(1.00, 'internal-unaffected-by-public', internalValidation: true);

        $this->assertSame(1, ProspectBudgetReservation::query()->where('category', 'provider')->count());
        $this->assertSame(1, ProspectBudgetReservation::query()->where('category', 'internal_provider')->count());
    }

    public function test_internal_validation_budget_fails_closed_with_its_own_limits_and_messages(): void
    {
        config()->set('profile_audit.internal_benchmark.enabled', true);
        config()->set('profile_audit.internal_benchmark.daily_limit_usd', 0.01);
        config()->set('profile_audit.internal_benchmark.authorized_total_usd', 1.00);
        $budget = app(ProspectBudgetService::class);

        $budget->reserve(0.01, 'internal-daily-one', internalValidation: true);

        try {
            $budget->reserve(0.01, 'internal-daily-two', internalValidation: true);
            $this->fail('Expected the internal validation daily budget to block the second reservation.');
        } catch (ProspectIntelligenceException $exception) {
            $this->assertSame('budget_exceeded', $exception->category);
            $this->assertStringContainsString('internal validation daily budget', $exception->getMessage());
        }

        ProspectBudgetReservation::query()->delete();
        ProspectUsageDay::query()->delete();
        config()->set('profile_audit.internal_benchmark.daily_limit_usd', 1.00);
        config()->set('profile_audit.internal_benchmark.authorized_total_usd', 0.01);

        $budget->reserve(0.01, 'internal-total-one', internalValidation: true);

        try {
            $budget->reserve(0.01, 'internal-total-two', internalValidation: true);
            $this->fail('Expected the internal validation total budget to block the second reservation.');
        } catch (ProspectIntelligenceException $exception) {
            $this->assertSame('total_budget_exceeded', $exception->category);
            $this->assertStringContainsString('internal validation total budget', $exception->getMessage());
        }
    }

    public function test_share_link_is_stable_and_anonymous_inline_access_is_session_bound(): void
    {
        $report = $this->completedReport();
        $report->forceFill([
            'anonymous_session_hash' => hash('sha256', 'different-anonymous-session'),
        ])->save();
        $access = app(ProspectReportAccessService::class);
        $first = $access->issueToken($report);
        $second = $access->issueToken($report->refresh());
        $this->assertSame($first, $second);
        $this->get(route('prospect-reports.show', ['token' => $first]))->assertSuccessful();

        Livewire::test(PublicProspectAnalysis::class)
            ->set('reportId', $report->getKey())
            ->assertDontSee($report->business_name);
    }

    public function test_provider_checkpoint_reuses_success_without_repeating_the_paid_call(): void
    {
        $search = $this->searchWithCandidate([
            'title' => 'Checkpoint Dental',
            'address' => '1 Main St, Chicago, IL 60601',
            'category' => 'Dentist',
            'rating' => ['value' => 4.8, 'votes_count' => 20],
            'place_id' => 'checkpoint-place',
            'cid' => 'checkpoint-cid',
        ]);
        $checkpoints = app(ProspectProviderCheckpointService::class);
        $calls = 0;
        $response = ['items' => [['title' => 'Checkpoint Dental']], 'cost_usd' => 0.001];
        $first = $checkpoints->run($search, null, 'test-operation', function () use (&$calls, $response): array {
            $calls++;

            return $response;
        });
        $second = $checkpoints->run($search, null, 'test-operation', function () use (&$calls): array {
            $calls++;

            return ['items' => [], 'cost_usd' => 1];
        });
        $this->assertSame($first, $second);
        $this->assertSame(1, $calls);
    }

    public function test_provider_failure_is_not_misreported_as_absent_from_rankings(): void
    {
        $target = [
            'title' => 'Failure Dental',
            'address' => '10 Main St, Chicago, IL 60601',
            'category' => 'Dentist',
            'rating' => ['value' => 4.7, 'votes_count' => 40],
            'place_id' => 'failure-place',
            'cid' => 'failure-cid',
        ];
        $search = $this->searchWithCandidate($target);
        $this->mock(DataForSeoClient::class, function (MockInterface $mock) use ($target): void {
            $mock->shouldReceive('businessInfoByIdentityLive')->once()->andReturn([
                'items' => [$target],
                'cost_usd' => 0.0054,
                'raw_status' => 200,
            ]);
            $mock->shouldReceive('googleMapsLiveAdvanced')->times(3)->andThrow(
                new ProfileOptimizationException('provider_unavailable', 'Maps unavailable.'),
            );
        });

        $report = app(ProspectReportService::class)->queue($search, $search->candidates[0]['key']);
        $report = app(ProspectReportService::class)->build($report);

        $this->assertSame('completed_partial', $report->status);
        $this->assertSame(
            ['provider_failure', 'provider_failure', 'provider_failure'],
            collect(data_get($report->search_visibility, 'queries'))->pluck('status')->all(),
        );
    }

    public function test_identity_mismatch_blocks_a_report_save(): void
    {
        $target = [
            'title' => 'Exact Dental',
            'address' => '20 Main St, Chicago, IL 60601',
            'category' => 'Dentist',
            'rating' => ['value' => 4.7, 'votes_count' => 40],
            'place_id' => 'exact-place',
            'cid' => 'exact-cid',
        ];
        $search = $this->searchWithCandidate($target);
        $this->mock(DataForSeoClient::class, fn (MockInterface $mock) => $mock
            ->shouldReceive('businessInfoByIdentityLive')->once()->andReturn([
                'items' => [[...$target, 'place_id' => 'wrong-place', 'cid' => 'wrong-cid']],
                'cost_usd' => 0.0054,
                'raw_status' => 200,
            ]));
        $report = app(ProspectReportService::class)->queue($search, $search->candidates[0]['key']);

        try {
            app(ProspectReportService::class)->build($report);
            $this->fail('Expected an identity mismatch.');
        } catch (ProspectIntelligenceException $exception) {
            $this->assertSame('identity_mismatch', $exception->category);
        }

        $this->assertSame('failed', $report->refresh()->status);
        $this->assertNull($report->business_snapshot);
    }

    public function test_admin_settings_record_environment_scoped_rights_review_and_budget(): void
    {
        $admin = $this->createAdminUser();
        $settings = app(ProspectSettingsService::class);
        $settings->recordRightsReview(
            $admin,
            ['https://dataforseo.com/terms-of-service'],
            ['no-login report', 'derived comparison', 'pdf'],
            ['video deferred'],
            'Provider content retained for at most 30 days.',
            null,
            true,
        );
        $settings->update([
            'public_enabled' => true,
            'rights_confirmed' => true,
            'ai_enabled' => true,
            'paused' => false,
            'daily_cost_limit_usd' => 1.00,
            'total_cost_limit_usd' => 1.00,
            'report_ttl_days' => 14,
            'provider_content_retention_days' => 30,
            'access_mode' => 'dev_code',
            'access_code' => 'controlled-dev-code',
        ], $admin);

        $this->assertTrue($settings->canRun());
        $this->assertDatabaseCount('prospect_rights_reviews', 1);
        $this->assertDatabaseHas('prospect_admin_audits', ['event' => 'settings_updated']);
        $this->actingAs($admin)
            ->get(ProspectIntelligenceSettings::getUrl([], true, 'admin'))
            ->assertSuccessful()
            ->assertSee('Controlled activation')
            ->assertSee('Actual spending');
    }

    public function test_public_search_selection_report_and_cost_accounting_reuse_the_shared_engine(): void
    {
        $target = [
            'title' => 'Northside Dental Care',
            'address' => '100 Main St, Chicago, IL 60601',
            'category' => 'Dentist',
            'rating' => ['value' => 4.7, 'votes_count' => 45],
            'description' => null,
            'work_time' => [
                'work_hours' => [
                    'timetable' => [
                        'monday' => [['open' => ['hour' => 9, 'minute' => 0], 'close' => ['hour' => 17, 'minute' => 0]]],
                    ],
                ],
            ],
            'place_id' => 'place-target',
            'cid' => 'cid-target',
            'location' => ['latitude' => 41.88, 'longitude' => -87.63],
            'additional_categories' => ['Cosmetic dentist', 'Dentist'],
            'attributes' => [
                'available_attributes' => [
                    'accessibility' => ['has_wheelchair_accessible_entrance'],
                ],
            ],
        ];
        $competitors = [
            ['title' => 'Nearby Dental', 'address' => '101 Main St, Chicago, IL 60601', 'category' => 'Dentist', 'rating' => ['value' => 4.8, 'votes_count' => 80], 'place_id' => 'place-a', 'cid' => 'cid-a', 'latitude' => 41.89, 'longitude' => -87.63],
            ['title' => 'Lakeview Dentistry', 'address' => '102 Lake St, Chicago, IL 60601', 'category' => 'Dentist', 'rating' => ['value' => 4.6, 'votes_count' => 120], 'place_id' => 'place-b', 'cid' => 'cid-b', 'latitude' => 41.88, 'longitude' => -87.66],
            ['title' => 'High Review Law Firm', 'address' => '103 LaSalle St, Chicago, IL 60601', 'category' => 'Law firm', 'rating' => ['value' => 4.9, 'votes_count' => 1000], 'place_id' => 'place-law', 'cid' => 'cid-law'],
        ];
        $this->mock(DataForSeoClient::class, function (MockInterface $mock) use ($target, $competitors): void {
            $mock->shouldReceive('businessInfoByIdentityLive')->once()->andReturn([
                'items' => [$target],
                'cost_usd' => 0.0054,
                'raw_status' => 200,
            ]);
            $mock->shouldReceive('googleMapsLiveAdvanced')->times(4)->andReturnUsing(
                fn (string $query): array => [
                    'items' => [$target, ...$competitors],
                    'cost_usd' => 0.002,
                    'raw_status' => 200,
                    'query' => $query,
                ],
            );
        });
        $scanGrid = null;
        $this->mock(GeographicRankingScanService::class, function (MockInterface $mock) use (&$scanGrid): void {
            $mock->shouldReceive('scan')->once()->andReturnUsing(function (...$arguments) use (&$scanGrid): array {
                $scanGrid = ['columns' => $arguments[11] ?? null, 'rows' => $arguments[12] ?? null];

                return ['points' => [], 'cost_usd' => 0.05];
            });
        });

        $search = app(PublicProspectDiscoveryService::class)->search('Northside Dental Care', 'Chicago');
        $this->assertSame('completed', $search->status);
        $this->assertCount(4, $search->candidates);
        $selected = collect($search->candidates)->firstWhere('place_id', 'place-target');
        $this->assertNotNull($selected);
        $report = app(ProspectReportService::class)->queue($search, $selected['key']);
        $report = app(ProspectReportService::class)->build($report);

        $this->assertSame('completed', $report->status);
        $this->assertSame('deterministic_fallback', $report->analysis_status);
        $this->assertCount(2, $report->competitor_comparison['competitors']);
        $this->assertNotContains('High Review Law Firm', collect($report->competitor_comparison['competitors'])->pluck('name')->all());
        // About 0.01 degrees north (0.7 miles) and 0.03 degrees west (1.5 miles).
        $distances = collect($report->competitor_comparison['competitors'])->pluck('distance_meters', 'name');
        $this->assertEqualsWithDelta(1112, $distances['Nearby Dental'], 5);
        $this->assertEqualsWithDelta(2484, $distances['Lakeview Dentistry'], 10);
        $shown = collect(app(ProspectReportPresentation::class)->competitorRows($report))->pluck('distance', 'name');
        $this->assertStringContainsString('0.7 miles', (string) $shown['Nearby Dental']);
        $this->assertStringContainsString('1.5 miles', (string) $shown['Lakeview Dentistry']);
        $this->assertStringContainsString($shown['Nearby Dental'], view('components.prospects.report-content', ['report' => $report])->render());
        $this->assertStringContainsString($shown['Nearby Dental'], view('prospects.report-pdf', ['report' => $report, 'calculator' => app(ProspectReportPdf::class)->calculatorAssumptions(null, null)])->render());
        $this->assertSame('place_id_exact', $report->identity_verification);
        $this->assertSame(9, data_get($report->business_snapshot, 'work_hours.monday.0.open.hour'));
        $this->assertSame(17, data_get($report->business_snapshot, 'work_hours.monday.0.close.hour'));
        $this->assertSame(['Cosmetic dentist', 'Dentist'], $report->business_snapshot['additional_categories']);
        $this->assertSame(['accessibility' => ['has_wheelchair_accessible_entrance']], $report->business_snapshot['available_attributes']);
        $this->assertSame([
            'Dentist in Chicago',
            'best Dentist in Chicago',
            'Dentist near Chicago',
        ], data_get($report->source_metadata, 'queries'));
        $this->assertStringContainsString('category and market overlap', $report->competitor_comparison['competitors'][0]['selection_reason']);
        $this->assertSame(45, $report->competitor_comparison['review_count']['target']);
        $this->assertSame(100, $report->competitor_comparison['review_count']['competitor_median']);
        $this->assertNotEmpty($report->opportunities);
        $this->assertNotEmpty($report->section_analysis);
        $this->assertNotEmpty($report->coverage_summary);
        $this->assertNotEmpty($report->evidence_graph);
        $this->assertSame('2026.12.02.1', $report->registry_version);
        $this->assertSame(['columns' => 10, 'rows' => 10], $scanGrid);
        // With no verified tracking term, exactly one category discovery query is scanned.
        $this->assertEqualsWithDelta(0.0134 + 1 * 0.05, (float) $report->actual_provider_cost_usd, 0.00001);
        $this->assertSame(4, $report->providerCalls()->where('status', 'succeeded')->count());
        $this->assertGreaterThan(0, ProviderCostEvent::query()->sum('amount_usd'));

        // A report stored before distances existed stays as it is; the new one made from it gets them.
        $comparison = $report->competitor_comparison;
        $comparison['competitors'] = array_map(fn (array $competitor): array => Arr::except($competitor, ['distance_meters']), $comparison['competitors']);
        $report->forceFill(['competitor_comparison' => $comparison, 'analysis_status' => 'completed_with_ai', 'expires_at' => now()->addDay()])->save();
        app(ProspectReportPresentation::class)->forReport($report);
        $stored = $report->fresh()->getAttributes();
        $other = $search->replicate()->forceFill(['uuid' => (string) Str::uuid(), 'anonymous_session_hash' => hash('sha256', 'another visitor')]);
        $other->save();
        $copy = app(ProspectReportService::class)->queue($other, $selected['key'], dispatch: false);
        $this->assertNotSame($report->getKey(), $copy->getKey());
        $this->assertSame($distances->all(), collect($copy->competitor_comparison['competitors'])->pluck('distance_meters', 'name')->all());
        $this->assertContains($shown['Nearby Dental'], array_column(app(ProspectReportPresentation::class)->forReport($copy)['competitors'], 'distance'));
        $this->assertSame($stored, $report->fresh()->getAttributes());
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
            ->assertSee('View the detailed technical audit');
        $this->get(route('prospect-reports.show', ['token' => $token, 'detailed' => 1]))
            ->assertSuccessful()
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive')
            ->assertSee('Key recommendations');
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
            ->assertSee('Get your free Google Business Profile audit');

        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        $this->actingAs($user);
        $this->assertFalse(ProspectDesk::canAccess());

        $this->actingAs($this->createAdminUser());
        $this->assertTrue(ProspectDesk::canAccess());
        $this->get(ProspectDesk::getUrl([], true, 'admin'))->assertSuccessful()->assertSee('Analyze one public business');
    }

    public function test_public_page_renders_a_single_autocomplete_field_without_a_paused_notice(): void
    {
        config()->set('services.google.maps_browser_key', 'test-browser-key');
        $this->get(route('prospect-analysis.index'))
            ->assertSuccessful()
            ->assertSee('Get my free audit')
            ->assertSee('Search for your business by name or address')
            ->assertDontSee('Public reviews are temporarily unavailable')
            ->assertDontSee('New analyses are paused');
    }

    public function test_place_id_search_uses_the_identity_lookup_path(): void
    {
        $target = [
            'title' => 'Autocomplete Dental',
            'address' => '500 Main St, Chicago, IL 60601',
            'category' => 'Dentist',
            'rating' => ['value' => 4.8, 'votes_count' => 30],
            'place_id' => 'ChIJAutocomplete',
            'cid' => 'cid-autocomplete',
        ];
        $this->mock(DataForSeoClient::class, fn (MockInterface $mock) => $mock
            ->shouldReceive('businessInfoByIdentityLive')->once()->withArgs(
                fn (string $locationName, ?string $placeId, ?string $cid): bool => $placeId === 'ChIJAutocomplete'
            )->andReturn([
                'items' => [$target],
                'cost_usd' => 0.0054,
                'raw_status' => 200,
            ]));

        $search = app(PublicProspectDiscoveryService::class)->search(
            null,
            'Chicago',
            null,
            'anonymous-place-session',
            internalValidation: false,
            placeId: 'ChIJAutocomplete',
        );

        $this->assertSame('completed', $search->status);
        $this->assertCount(1, $search->candidates);
        $this->assertSame('ChIJAutocomplete', $search->candidates[0]['place_id']);
        $this->assertSame('Autocomplete Dental', $search->candidates[0]['name']);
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
        $contentColumns = [
            'profile_snapshot', 'source_comparison', 'business_data', 'local_visibility', 'google_search_keywords',
            'search_demand', 'search_intelligence', 'prepared_work', 'management_plan', 'business_understanding',
        ];
        $report->forceFill([
            ...array_fill_keys($contentColumns, ['provider' => 'content']),
            'address' => '100 Main St',
            'category' => 'Dentist',
            'cid' => '123',
            'readiness_score' => 70,
            'readiness_score_methodology' => 6,
            'place_id' => 'place-kept',
            'expires_at' => now()->subMinute(),
            'observed_at' => now()->subDays(31),
        ])->save();

        app(ProspectReportAccessService::class)->purgeExpired();

        $report->refresh();
        $this->assertSame('retention_expired', $report->status);
        $this->assertNull($report->business_snapshot);
        $this->assertNull($report->competitor_comparison);
        foreach ([...$contentColumns, 'address', 'category', 'cid', 'readiness_score', 'readiness_score_methodology'] as $column) {
            $this->assertNull($report->getAttribute($column), $column);
        }
        $this->assertSame('place-kept', $report->place_id);
        $this->assertModelMissing($draft);
        $this->assertDatabaseCount('prospect_contacts', 0);
    }

    public function test_several_expired_reports_are_purged_together_with_separate_dead_links(): void
    {
        $first = $this->completedReport();
        $second = $first->replicate();
        $second->forceFill(['uuid' => (string) Str::uuid(), 'listing_key' => 'second-listing', 'public_token_hash' => hash('sha256', 'second')])->save();
        $live = $first->replicate();
        $live->forceFill(['uuid' => (string) Str::uuid(), 'listing_key' => 'live-listing', 'public_token_hash' => hash('sha256', 'live')])->save();
        ProspectReport::query()->whereKey([$first->getKey(), $second->getKey()])->update(['expires_at' => now()->subMinute()]);
        $before = [$first->public_token_hash, $second->public_token_hash];

        app(ProspectReportAccessService::class)->purgeExpired();

        $first->refresh();
        $second->refresh();
        $this->assertSame(['retention_expired', 'retention_expired'], [$first->status, $second->status]);
        $this->assertNull($second->business_snapshot);
        $this->assertNotSame($first->public_token_hash, $second->public_token_hash);
        $this->assertNotContains($first->public_token_hash, $before);
        $this->assertNotContains($second->public_token_hash, $before);
        $this->assertSame('completed', $live->refresh()->status);
        $this->assertNotNull($live->business_snapshot);
    }

    public function test_selected_evidence_refresh_scans_only_the_top_term_and_keeps_history(): void
    {
        $this->travelTo(now());
        config()->set('profile_audit.internal_benchmark.enabled', true);
        config()->set('profile_audit.internal_benchmark.authorized_total_usd', 5.00);
        config()->set('profile_audit.internal_benchmark.daily_limit_usd', 5.00);
        $source = $this->completedReport();
        $source->forceFill([
            'business_snapshot' => [...$source->business_snapshot, 'business_name' => 'Example Dental', 'place_id' => 'place-report', 'address' => '100 Main St, Chicago, IL 60601', 'location' => ['latitude' => 41.8, 'longitude' => -87.6]],
            'search_visibility' => ['queries' => [], 'geographic' => [[
                'keyword' => 'old term',
                'points' => [],
                'configuration' => ['grid_columns' => 7, 'grid_rows' => 7],
                'grid' => ['columns' => 7, 'rows' => 7],
            ]]],
        ])->save();

        $this->mock(DataForSeoClient::class, function (MockInterface $mock): void {
            $mock->shouldReceive('googleReviewsLive')->once()->andReturn([
                'items' => [['title' => 'Example Dental', 'items' => [['review_text' => 'Long wait.', 'rating' => ['value' => 2], 'timestamp' => '2026-10-01 10:00:00 +00:00']]]],
                'cost_usd' => 0.00375,
                'task_id' => 'task-1',
            ]);
        });
        $this->mock(KeywordIntelligenceService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('buildPortfolio')->once()->andReturn([
                'status' => 'available',
                'keywords' => [],
                'geo_tracking_candidates' => [['keyword' => 'dentist chicago'], ['keyword' => 'second term']],
                'research' => ['provider_cost_usd' => 0.12],
            ]);
        });
        $refreshScanGrid = null;
        $this->mock(GeographicRankingScanService::class, function (MockInterface $mock) use (&$refreshScanGrid): void {
            $mock->shouldReceive('scan')->once()->withArgs(fn (string $keyword): bool => $keyword === 'dentist chicago')
                ->andReturnUsing(function (...$arguments) use (&$refreshScanGrid): array {
                    $refreshScanGrid = ['columns' => $arguments[11] ?? null, 'rows' => $arguments[12] ?? null];

                    return ['keyword' => 'dentist chicago', 'points' => [], 'competitors' => [], 'cost_usd' => 0.098];
                });
        });

        $report = app(ProspectReportService::class)->refreshSelectedEvidence($source);

        $this->assertNotSame($source->uuid, $report->uuid);
        $this->assertSame('dentist chicago', data_get($report->search_visibility, 'geographic.0.keyword'));
        $this->assertSame('old term', data_get($report->search_visibility, 'historical_geographic.0.keyword'));
        $this->assertSame(7, data_get($report->search_visibility, 'historical_geographic.0.grid.columns'));
        $this->assertSame(['columns' => 10, 'rows' => 10], $refreshScanGrid);
        $this->assertSame(1, data_get($report->business_snapshot, 'reviews_activity.sampled_count'));
        $this->assertEqualsWithDelta(0.22175, (float) $report->actual_provider_cost_usd, 0.0001);
        $this->assertSame('old term', data_get($source->fresh()->search_visibility, 'geographic.0.keyword'));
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
