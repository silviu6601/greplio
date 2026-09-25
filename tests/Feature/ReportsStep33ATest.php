<?php

namespace Tests\Feature;

use App\Constants\CustomerIssueStatus;
use App\Constants\LocationStatus;
use App\Constants\ReportPeriodType;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\Reports;
use App\Models\BusinessProfileSnapshot;
use App\Models\CustomerIssue;
use App\Models\Location;
use App\Models\ReportExecutiveSummary;
use App\Models\Review;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WeeklyReport;
use App\Services\Greplio\Ai\GreplioAiResult;
use App\Services\Greplio\Ai\GreplioAiRouter;
use App\Services\Greplio\Forensics\ReviewReportStep33aArtifact;
use App\Services\Greplio\Reports\ReportExecutiveIntelligence;
use App\Services\Greplio\Reports\ReportExecutiveReportService;
use App\Services\Greplio\Reports\ReportPeriodCanonicalizer;
use App\Services\Greplio\Reports\ReportTruthPacketBuilder;
use App\Services\TenantPermissionService;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Support\Facades\File;
use Livewire\Livewire;
use Mockery;

/**
 * Step 33A — Reports executive value + truth audit (shadow).
 *
 * Covers the confirmed runtime regression, the deterministic truth packet, the
 * conservative outcome wording, repeated-issue aggregation, the executive
 * summary guardrails, fingerprint reuse, last-good behaviour, the no-AI render
 * guarantee and the admin-only archive download.
 */
class ReportsStep33ATest extends FeatureTest
{
    /**
     * @return array{0: Tenant, 1: User}
     */
    private function actor(): array
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEWS,
        ]);

        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        return [$tenant, $user];
    }

    private function location(Tenant $tenant, string $name, float $rating = 4.4, int $reviews = 120): Location
    {
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => $name,
            'status' => LocationStatus::ACTIVE,
        ]);

        BusinessProfileSnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => $rating,
            'review_count' => $reviews,
            'synced_at' => now(),
        ]);

        return $location;
    }

    public function test_reports_add_automatic_report_action_mounts_without_runtime_error(): void
    {
        [$tenant] = $this->actor();
        $this->location($tenant, 'Runtime Bar');

        /* The exact DEV failure path: Reports → "Add automatic report". */
        $modalHtml = Livewire::test(Reports::class)
            ->mountAction('automaticReport')
            ->assertOk()
            ->getMountedActionModalHtml();

        $this->assertStringContainsString('How often?', $modalHtml);

        Livewire::test(Reports::class)
            ->mountAction('generateReport')
            ->assertOk();
    }

    public function test_truth_packet_is_deterministic_and_every_fact_has_provenance(): void
    {
        [$tenant] = $this->actor();
        $location = $this->location($tenant, 'Deterministic Bar', 4.2, 300);

        $builder = app(ReportTruthPacketBuilder::class);
        $week = app(ReportPeriodCanonicalizer::class)->canonicalWeek(CarbonImmutable::now());

        Review::factory()->count(3)->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 4,
            'reviewed_at' => $week['start']->addHours(12),
        ]);

        $first = $builder->build($tenant, $week['start'], $week['end'], [$location->id], 'weekly');
        $second = $builder->build($tenant, $week['start'], $week['end'], [$location->id], 'weekly');

        $this->assertSame(
            collect($first['facts'])->pluck('statement')->all(),
            collect($second['facts'])->pluck('statement')->all(),
        );

        foreach ($first['facts'] as $fact) {
            $this->assertNotEmpty($fact['source'], 'Every fact must carry machine-verifiable provenance.');
            $this->assertNotEmpty($fact['statement']);
        }

        $this->assertSame(3, $first['reviews']['new_reviews_period']);
        $this->assertArrayHasKey('owner_rating_and_review_count', $first['provenance']);
    }

    public function test_outcomes_are_conservative_and_never_claim_causation(): void
    {
        [$tenant] = $this->actor();
        $location = $this->location($tenant, 'Causation Bar');

        $packet = app(ReportTruthPacketBuilder::class)->build(
            $tenant,
            CarbonImmutable::now()->subWeek()->startOfWeek(),
            CarbonImmutable::now()->subWeek()->endOfWeek(),
            [$location->id],
            'weekly',
        );

        $this->assertFalse($packet['outcomes']['causation_claimed']);
        $this->assertStringContainsString('never claims', (string) $packet['outcomes']['statement']);
        $this->assertArrayHasKey('too_early_to_judge', $packet['outcomes']);
        $this->assertSame([], $packet['outcomes']['verified_outcome']);
    }

    public function test_repeated_issue_labels_are_aggregated_not_repeated(): void
    {
        [$tenant] = $this->actor();
        $locations = [
            $this->location($tenant, 'Repeat One'),
            $this->location($tenant, 'Repeat Two'),
            $this->location($tenant, 'Repeat Three'),
        ];

        /*
         * Step 38A.2 — repeated-problem aggregation reads the canonical grouped
         * Customer Issues truth, so the fixture builds canonical problems (one
         * per location, same problem identity) rather than legacy rows.
         */
        foreach ($locations as $index => $location) {
            $this->canonicalProblem($tenant, $location, $index + 1);
        }

        $packet = app(ReportTruthPacketBuilder::class)->build(
            $tenant,
            CarbonImmutable::now()->subWeek()->startOfWeek(),
            CarbonImmutable::now()->subWeek()->endOfWeek(),
            [],
            'weekly',
        );

        $waitTime = collect($packet['repeated_issues'])->firstWhere('issue_type', 'WAIT_TIME');

        $this->assertNotNull($waitTime);
        $this->assertSame(3, $waitTime['location_count']);
        $this->assertSame(6, $waitTime['rows'], 'rows are the evidence rows behind the grouped problems');
        $this->assertSame(6, $waitTime['current_period_mentions']);

        /* One aggregated fact instead of three repeated labels. */
        $issueFacts = collect($packet['facts'])->where('kind', 'recurring_issue');
        $this->assertSame(1, $issueFacts->count());
        $this->assertStringContainsString('3 locations', (string) $issueFacts->first()['statement']);
    }

    public function test_executive_summary_validator_rejects_invented_numbers_and_causation(): void
    {
        [$tenant] = $this->actor();
        $location = $this->location($tenant, 'Validator Bar');
        $intelligence = app(ReportExecutiveIntelligence::class);

        $packet = app(ReportTruthPacketBuilder::class)->build(
            $tenant,
            CarbonImmutable::now()->subWeek()->startOfWeek(),
            CarbonImmutable::now()->subWeek()->endOfWeek(),
            [$location->id],
            'weekly',
        );

        $invented = $intelligence->validate($packet, [
            'executive_summary' => ['Greplio generated 9,999 new reviews this period.'],
            'attention_priority' => [],
            'positive_change' => [],
            'negative_change' => [],
            'outcome_summary' => [],
            'next_period_focus' => [],
        ]);
        $this->assertFalse($invented['ok']);
        $this->assertTrue((bool) collect($invented['errors'])->contains(fn (string $e): bool => str_starts_with($e, 'invented_number')));

        $causation = $intelligence->validate($packet, [
            'executive_summary' => ['The published post caused by Greplio improved rankings.'],
            'attention_priority' => [],
            'positive_change' => [],
            'negative_change' => [],
            'outcome_summary' => [],
            'next_period_focus' => [],
        ]);
        $this->assertFalse($causation['ok']);

        $gating = $intelligence->validate($packet, [
            'executive_summary' => ['Ask only happy customers for a 5 star review.'],
            'attention_priority' => [],
            'positive_change' => [],
            'negative_change' => [],
            'outcome_summary' => [],
            'next_period_focus' => [],
        ]);
        $this->assertFalse($gating['ok']);

        /* Correct negative language must pass. */
        $negated = $intelligence->validate($packet, [
            'executive_summary' => ['Greplio makes no ranking claims and never asks for 5-star reviews.'],
            'attention_priority' => [],
            'positive_change' => [],
            'negative_change' => [],
            'outcome_summary' => [],
            'next_period_focus' => [],
        ]);
        $this->assertTrue($negated['ok'], json_encode($negated['errors']));
    }

    /**
     * @return array<string, mixed>
     */
    private function summaryPayload(): array
    {
        return [
            'executive_summary' => ['Greplio monitored this location and stored new review activity.'],
            'attention_priority' => [],
            'positive_change' => [],
            'negative_change' => [],
            'outcome_summary' => [],
            'next_period_focus' => ['Continue monitoring.'],
        ];
    }

    private function fakeRouter(int $times = 1): void
    {
        $result = new GreplioAiResult(
            task: 'report_executive_intelligence',
            provider: 'deepseek',
            model: 'deepseek-v4-pro',
            protocol: 'responses',
            content: (string) json_encode($this->summaryPayload()),
            structured: $this->summaryPayload(),
            requestId: 'test-request',
            inputTokens: 100,
            outputTokens: 100,
            reasoningTokens: 10,
            latencyMs: 5.0,
        );

        $mock = Mockery::mock(GreplioAiRouter::class);
        $mock->shouldReceive('run')->times($times)->andReturn($result);
        app()->instance(GreplioAiRouter::class, $mock);
    }

    public function test_identical_truth_reuses_the_summary_with_zero_ai_calls(): void
    {
        [$tenant] = $this->actor();
        $location = $this->location($tenant, 'Fingerprint Bar');
        $this->fakeRouter(times: 1);

        $builder = app(ReportTruthPacketBuilder::class);
        $intelligence = app(ReportExecutiveIntelligence::class);
        $week = app(ReportPeriodCanonicalizer::class)->canonicalWeek(CarbonImmutable::now());

        $packet = $builder->build($tenant, $week['start'], $week['end'], [$location->id], 'weekly');
        $first = $intelligence->summarize($tenant, $packet);
        $second = $intelligence->summarize($tenant, $packet);

        $this->assertSame(ReportExecutiveSummary::STATUS_OK, $first['status']);
        $this->assertSame(1, $first['ai_calls']);
        $this->assertSame(ReportExecutiveSummary::STATUS_REUSED, $second['status']);
        $this->assertSame(0, $second['ai_calls'], 'Unchanged truth must reuse the stored summary.');
        $this->assertSame($first['fingerprint'], $second['fingerprint']);
        $this->assertSame(1, ReportExecutiveSummary::query()->where('tenant_id', $tenant->id)->count());
    }

    public function test_provider_failure_keeps_the_last_good_summary(): void
    {
        [$tenant] = $this->actor();
        $location = $this->location($tenant, 'Last Good Bar');
        $this->fakeRouter(times: 1);

        $builder = app(ReportTruthPacketBuilder::class);
        $week = app(ReportPeriodCanonicalizer::class)->canonicalWeek(CarbonImmutable::now());
        $packet = $builder->build($tenant, $week['start'], $week['end'], [$location->id], 'weekly');

        $good = app(ReportExecutiveIntelligence::class)->summarize($tenant, $packet);
        $this->assertSame(ReportExecutiveSummary::STATUS_OK, $good['status']);

        $failing = Mockery::mock(GreplioAiRouter::class);
        $failing->shouldReceive('run')->andThrow(new \RuntimeException('provider down'));
        app()->instance(GreplioAiRouter::class, $failing);

        $result = app(ReportExecutiveIntelligence::class)->summarize($tenant, $packet, ['refresh' => true]);

        $this->assertSame(ReportExecutiveSummary::STATUS_FAILED, $result['status']);
        $this->assertSame($good['payload']['executive_summary'], $result['payload']['executive_summary']);
    }

    public function test_report_render_makes_no_ai_call(): void
    {
        [$tenant] = $this->actor();
        $location = $this->location($tenant, 'Render Bar');
        $this->fakeRouter(times: 1);

        $service = app(ReportExecutiveReportService::class);
        $week = app(ReportPeriodCanonicalizer::class)->canonicalWeek(CarbonImmutable::now());

        $built = $service->build($tenant, $week['start'], $week['end'], [$location->id], 'weekly');
        app(ReportExecutiveIntelligence::class)->summarize($tenant, $built['packet']);

        $router = Mockery::mock(GreplioAiRouter::class);
        $router->shouldNotReceive('run');
        app()->instance(GreplioAiRouter::class, $router);

        $rendered = app(ReportExecutiveReportService::class)->build($tenant, $week['start'], $week['end'], [$location->id], 'weekly');

        $this->assertTrue((bool) $rendered['report']['ai_used']);
        $this->assertNotEmpty($rendered['report']['A_executive_summary']);
    }

    public function test_deterministic_report_remains_useful_without_ai(): void
    {
        [$tenant] = $this->actor();
        $location = $this->location($tenant, 'No AI Bar');

        $week = app(ReportPeriodCanonicalizer::class)->canonicalWeek(CarbonImmutable::now());
        $built = app(ReportExecutiveReportService::class)->build($tenant, $week['start'], $week['end'], [$location->id], 'weekly');

        $this->assertFalse((bool) $built['report']['ai_used']);
        $this->assertNotEmpty($built['report']['A_executive_summary']);
        $this->assertArrayHasKey('empty_message', $built['report']['B_needs_your_attention']);
        $this->assertNotEmpty($built['report']['D_what_greplio_did']['automatic_monitoring_or_maintenance']);
        $this->assertFalse((bool) $built['report']['E_outcomes']['causation_claimed']);
    }

    public function test_period_canonicalizer_rules_and_origin_classification(): void
    {
        $canonicalizer = app(ReportPeriodCanonicalizer::class);

        $week = $canonicalizer->canonicalWeek(CarbonImmutable::parse('2026-09-16'));
        $this->assertSame('2026-09-14', $week['start']->toDateString());
        $this->assertSame('2026-09-20', $week['end']->toDateString());

        $month = $canonicalizer->canonicalMonth(CarbonImmutable::parse('2026-08-03'));
        $this->assertSame('2026-08-01', $month['start']->toDateString());
        $this->assertSame('2026-08-31', $month['end']->toDateString());

        [$tenant] = $this->actor();

        $scheduled = WeeklyReport::query()->create([
            'tenant_id' => $tenant->id,
            'period_type' => ReportPeriodType::WEEKLY,
            'period_start' => '2026-09-14',
            'period_end' => '2026-09-20',
            'location_scope' => 'all',
            'location_scope_key' => 'all',
            'summary_text' => 'Weekly HQ report for 2026-09-14 to 2026-09-20.',
            'metrics' => [],
            'recommended_actions' => [],
            'generated_at' => now(),
        ]);
        $this->assertTrue($canonicalizer->isCanonicalPeriod($scheduled));
        $this->assertSame(ReportPeriodCanonicalizer::ORIGIN_SCHEDULED_AUTOMATIC, $canonicalizer->origin($scheduled));

        $legacy = WeeklyReport::query()->create([
            'tenant_id' => $tenant->id,
            'period_type' => 'week',
            'period_start' => '2026-09-15',
            'period_end' => '2026-09-22',
            'location_scope' => 'all',
            'location_scope_key' => 'all',
            'summary_text' => 'Legacy week report.',
            'metrics' => [],
            'recommended_actions' => [],
            'generated_at' => now(),
        ]);
        $this->assertFalse($canonicalizer->isCanonicalPeriod($legacy));
        $this->assertSame(ReportPeriodCanonicalizer::ORIGIN_LEGACY, $canonicalizer->origin($legacy));
        $this->assertTrue($canonicalizer->overlaps($legacy, $scheduled));
    }

    public function test_reports_archive_download_requires_authentication(): void
    {
        $tenant = $this->createTenant();
        $thrown = null;

        try {
            $this->get(route('dashboard.reports-archive.download', $tenant));
        } catch (AuthenticationException $exception) {
            $thrown = $exception;
        }

        $this->assertInstanceOf(AuthenticationException::class, $thrown);
    }

    public function test_reports_archive_download_is_tenant_admin_only(): void
    {
        $tenant = $this->createTenant();
        $foreignTenant = $this->createTenant();
        $admin = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $admin, TenancyPermissionConstants::ROLE_ADMIN);

        $path = storage_path('app/greplio/reports/testing/reports-test-archive.zip');
        config()->set('services.greplio.reports_archive_path', $path);
        File::ensureDirectoryExists(dirname($path));
        File::put($path, 'zip-placeholder');

        try {
            $this->withExceptionHandling();

            $this->actingAs($admin)
                ->get(route('dashboard.reports-archive.download', $tenant))
                ->assertOk();

            $foreignAdmin = $this->createUser($foreignTenant);
            app(TenantPermissionService::class)->assignTenantUserRole($foreignTenant, $foreignAdmin, TenancyPermissionConstants::ROLE_ADMIN);

            $this->actingAs($foreignAdmin)
                ->get(route('dashboard.reports-archive.download', $tenant))
                ->assertForbidden();
        } finally {
            File::delete($path);
            config()->set('services.greplio.reports_archive_path', null);
        }
    }

    public function test_artifact_contract_files_exist_in_a_built_archive(): void
    {
        [$tenant] = $this->actor();
        $location = $this->location($tenant, 'Artifact Bar');

        $week = app(ReportPeriodCanonicalizer::class)->canonicalWeek(CarbonImmutable::now());
        $built = app(ReportExecutiveReportService::class)->build($tenant, $week['start'], $week['end'], [$location->id], 'weekly');

        $artifact = app(ReviewReportStep33aArtifact::class);
        $result = $artifact->build([
            'generated_at' => now()->toIso8601String(),
            'tenant_id' => (int) $tenant->id,
            'provider' => null,
            'model' => null,
            'ai_calls' => 0,
            'period_audit' => [],
            'shadow' => [
                'weekly_single_location' => [
                    'packet' => $built['packet'],
                    'report' => $built['report'],
                    'ai' => null,
                    'current' => null,
                ],
            ],
            'safety_audit' => ['PASS' => true],
        ], storage_path('app/greplio/reports/testing-artifact'));

        try {
            $this->assertFileExists($result['path']);
            $this->assertTrue((bool) ($result['secret_scan']['clean'] ?? false));

            foreach ([
                'README.md',
                'HUMAN-READABLE-REPORT.md',
                'MANIFEST.json',
                'SHA256SUMS',
                'secret-scan.json',
                'current/stored-reports.json',
                'architecture/report-architecture.md',
                'period-audit/canonical-period-rules.md',
                'truth-packets/weekly_single_location.json',
                'vnext/weekly_single_location.json',
                'comparisons/weekly_single_location-current-vs-vnext.json',
                'prompt/role.md',
                'playbook/playbook.json',
                'evidence/safety-audit.json',
            ] as $relative) {
                $this->assertContains($relative, $result['files'], "archive is missing {$relative}");
            }
        } finally {
            File::deleteDirectory(storage_path('app/greplio/reports/testing-artifact'));
            File::delete(storage_path('app/greplio/reports/testing-artifact.zip'));
        }
    }

    /**
     * Canonical grouped problem: one location + one problem identity, backed by
     * raw analysed review rows (which must never be counted as problems).
     */
    private function canonicalProblem(Tenant $tenant, Location $location, int $reviews): void
    {
        foreach (range(1, $reviews) as $i) {
            $review = Review::factory()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $location->id,
                'rating' => 2,
                'created_at' => now()->subDays(2)->addMinutes($i),
                'reviewed_at' => now()->subDays(2)->addMinutes($i),
            ]);

            $issue = CustomerIssue::factory()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $location->id,
                'review_id' => $review->id,
                'status' => CustomerIssueStatus::NEEDS_ATTENTION,
                'created_at' => now()->subDays(2),
            ]);

            $issue->analysis()->update(['primary_issue_code' => 'WAIT_TIME']);
        }
    }
}
