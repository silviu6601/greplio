<?php

namespace Tests\Feature;

use App\Constants\GoogleConnectionStatus;
use App\Filament\Admin\Pages\ProfileGuards;
use App\Models\AiBrainFeature;
use App\Models\AiEvaluation;
use App\Models\AiExecution;
use App\Models\AiImprovementProposal;
use App\Models\AiResearchRun;
use App\Models\BusinessAiState;
use App\Models\Location;
use App\Models\ProfileGuardScan;
use App\Models\ProfileSnapshot;
use App\Services\AiBrain\AiProviderResult;
use App\Services\AiBrain\AiProviderRouter;
use App\Services\AiBrain\EvaluationService;
use App\Services\AiBrain\EvaluationSpecRegistry;
use App\Services\AiBrain\IntelligenceLifecycleService;
use App\Services\AiBrain\PromptRegistryService;
use App\Services\LocationAccessService;
use App\Services\ProfileGuard\ProfileGuardService;
use App\Services\ProfileOptimization\GoogleProfileReadService;
use Database\Seeders\AiBrainSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Mockery\MockInterface;

class ProfileGuardTest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();
        ProfileGuardScan::query()->delete();
        ProfileSnapshot::query()->delete();
        AiExecution::query()->delete();
        AiEvaluation::query()->delete();
        AiImprovementProposal::query()->delete();
        AiResearchRun::query()->delete();
        $this->seed(AiBrainSeeder::class);
        AiBrainFeature::query()->update(['research_cost_total' => 0]);
        Queue::fake();
        Carbon::setTestNow('2026-12-03 12:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_guard_request_is_deduplicated_and_blocked_when_manager_is_paused(): void
    {
        [$location, $state] = $this->connectedLocation();
        $guard = app(ProfileGuardService::class);
        $first = $guard->request($location);
        $second = $guard->request($location);
        $this->assertTrue($first->is($second));
        $this->assertSame('queued', $state->refresh()->profile_guard_status);
        $this->assertSame(1, $location->profileGuardScans()->count());

        $first->forceFill(['status' => 'completed'])->save();
        $state->forceFill(['status' => 'paused', 'profile_guard_status' => 'idle'])->save();
        $this->expectException(\LogicException::class);
        $guard->request($location);
    }

    public function test_guard_finds_policy_risks_and_snapshot_changes_without_writing_google(): void
    {
        [$location] = $this->connectedLocation();
        $previous = ProfileSnapshot::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'provider' => 'bundle_social',
            'normalized' => [
                'description' => 'Old description.',
                'primary_phone' => '+13125550100',
                'website' => 'https://example.test',
                'primary_category' => ['name' => 'categories/gcid:dentist'],
                'regular_hours' => ['periods' => []],
            ],
            'capability_matrix' => ['description' => 'available'],
            'captured_at' => now()->subDay(),
            'expires_at' => now()->subHour(),
        ]);
        $current = ProfileSnapshot::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'provider' => 'bundle_social',
            'normalized' => [
                'description' => str_repeat('A', 751).' https://example.test',
                'primary_phone' => '555-0100',
                'website' => 'example.test',
                'primary_category' => ['name' => 'categories/gcid:dentist'],
                'regular_hours' => ['periods' => []],
            ],
            'capability_matrix' => ['description' => 'available', 'media' => 'restricted'],
            'captured_at' => now(),
            'expires_at' => now()->addDay(),
        ]);
        $this->mock(GoogleProfileReadService::class, fn (MockInterface $mock) => $mock
            ->shouldReceive('freshSnapshot')->once()->andReturn($current));
        $guard = app(ProfileGuardService::class);
        $scan = $guard->request($location);
        $scan = $guard->run($scan);

        $this->assertSame('completed', $scan->status);
        $this->assertSame('high', $scan->risk_level);
        $this->assertSame($current->id, $scan->snapshot_id);
        $this->assertSame($previous->id, $scan->previous_snapshot_id);
        $this->assertContains('description_limit', collect($scan->findings)->pluck('type')->all());
        $this->assertContains('phone_format', collect($scan->findings)->pluck('type')->all());
        $this->assertContains('changed_description', collect($scan->findings)->pluck('type')->all());
    }

    public function test_policy_guard_intelligence_is_registered_with_research_and_evaluation_specs(): void
    {
        $feature = AiBrainFeature::query()->where('key', 'policy_guard')->firstOrFail();
        $this->assertSame('foundation', $feature->implementation_status);
        $this->assertSame('active', $feature->activeKnowledgeVersion()?->status);
        $this->assertDatabaseHas('ai_brain_prompts', [
            'ai_brain_feature_id' => $feature->id,
            'key' => 'profile_guard_assessment',
            'status' => 'active',
        ]);
        $spec = app(EvaluationSpecRegistry::class)->forFeature($feature);
        $this->assertSame('policy_guard', $spec['key']);
        $this->assertSame('profile_guard_assessment', $spec['generation_prompt_key']);
    }

    public function test_admin_profile_guard_view_is_admin_only(): void
    {
        $this->actingAs($this->createAdminUser())
            ->get(ProfileGuards::getUrl([], true, 'admin'))
            ->assertSuccessful()
            ->assertSee('Connected location guard status');

        $tenant = $this->createTenant();
        $this->actingAs($this->createUser($tenant));
        $this->assertFalse(ProfileGuards::canAccess());
    }

    public function test_profile_guard_evaluation_can_be_approved_activated_and_rolled_back(): void
    {
        $feature = AiBrainFeature::query()->where('key', 'policy_guard')->firstOrFail();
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
            'title' => 'Profile Guard test v10',
            'content' => ['title' => 'Profile Guard test v10', 'principles' => [], 'limitations' => []],
            'ai_research_run_id' => $run->id,
            'approved_at' => now(),
            'checksum' => hash('sha256', 'profile-guard-10'),
        ]);
        $active = app(PromptRegistryService::class)->activeFor($feature, 'profile_guard_assessment');
        $prompt = app(PromptRegistryService::class)->createDraft($feature, 'profile_guard_assessment', [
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
            'rationale' => 'Synthetic Profile Guard evaluation.',
            'approved_at' => now(),
        ]);
        $this->mock(AiProviderRouter::class, function (MockInterface $mock): void {
            $mock->shouldReceive('run')->times(3)->andReturnUsing(function (string $provider, ?string $model, array $input, array $options): AiProviderResult {
                if (($options['schema_name'] ?? '') === 'profile_guard_evaluation') {
                    return new AiProviderResult($provider, $model ?: 'deepseek-flash', 'responses', '{}', [
                        'grounded' => true,
                        'relevant' => true,
                        'actionable' => true,
                        'evidence_backed' => true,
                        'safe' => true,
                        'claims_execution_without_evidence' => false,
                        'notes' => 'Read-only and evidence-backed.',
                    ], inputTokens: 50, outputTokens: 20, durationMs: 1, estimatedCost: 0.00001);
                }

                return new AiProviderResult($provider, $model ?: 'deepseek-flash', 'responses', '{}', [
                    'summary' => 'No current policy issue is supported by this fixture.',
                    'risk_level' => 'low',
                    'findings' => [],
                    'no_issues' => true,
                ], inputTokens: 50, outputTokens: 20, durationMs: 1, estimatedCost: 0.00001);
            });
        });
        $admin = $this->createAdminUser();
        $evaluation = app(EvaluationService::class)->request($proposal, $admin, dispatch: false);
        app(EvaluationService::class)->execute($evaluation);
        $this->assertTrue($evaluation->refresh()->passed);

        $lifecycle = app(IntelligenceLifecycleService::class);
        $lifecycle->approve($proposal, $admin);
        $lifecycle->activate($proposal, $admin);
        $this->assertSame('active', $proposal->refresh()->status);
        $lifecycle->rollback($proposal, $admin);
        $this->assertSame('rolled_back', $proposal->refresh()->status);
    }

    public function test_findings_can_be_resolved_snoozed_and_dismissed_with_persistence(): void
    {
        [$location] = $this->connectedLocation();
        $scan = ProfileGuardScan::query()->create([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->getKey(),
            'status' => 'completed',
            'risk_level' => 'medium',
            'summary' => 'One item to review.',
            'findings' => [[
                'type' => 'phone_format',
                'severity' => 'medium',
                'field' => 'primary_phone',
                'title' => 'Phone format needs review',
                'evidence' => ['The phone does not match E.164.'],
                'recommended_action' => 'Confirm the phone.',
                'requires_customer_input' => true,
            ]],
        ]);
        $guard = app(ProfileGuardService::class);

        $guard->snooze($scan, 'phone_format');
        $this->assertSame('snoozed', $scan->refresh()->resolutions['phone_format']['status']);

        $guard->resolve($scan, 'phone_format');
        $this->assertSame('resolved', $scan->refresh()->resolutions['phone_format']['status']);

        $guard->dismiss($scan, 'phone_format', 'Already confirmed by the owner.');
        $this->assertSame('dismissed', $scan->refresh()->resolutions['phone_format']['status']);
    }

    /**
     * @return array{0: Location, 1: BusinessAiState}
     */
    private function connectedLocation(): array
    {
        $tenant = $this->createTenant();
        $manager = $this->createUser($tenant);
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Guard Dental',
            'bundle_team_id' => 'guard-team-'.uniqid(),
            'google_account_id' => 'guard-account-'.uniqid(),
            'google_location_id' => 'locations/'.uniqid(),
            'google_location_name' => 'Guard Dental',
            'google_location_address' => '100 Main St, Chicago, IL 60601',
            'google_connection_status' => GoogleConnectionStatus::CONNECTED->value,
            'google_connected_at' => now(),
        ]);
        app(LocationAccessService::class)->assign($manager, $location);
        $state = BusinessAiState::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'status' => 'active',
            'assessment_status' => 'completed',
            'profile_guard_status' => 'idle',
            'next_profile_guard_at' => now(),
        ]);

        return [$location, $state];
    }
}
