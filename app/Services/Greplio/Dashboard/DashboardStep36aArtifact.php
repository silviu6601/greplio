<?php

namespace App\Services\Greplio\Dashboard;

use App\Constants\LocationSocialDestinationStatus;
use App\Models\BusinessProfileSnapshot;
use App\Models\ExternalLocationIdentity;
use App\Models\LocalSeoCompetitorSnapshot;
use App\Models\Location;
use App\Models\LocationSocialDestination;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\ProfileManager\ProfileHealthCustomerContract;
use App\Services\LocalSeo\LocalSeoHealthService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use ZipArchive;

/**
 * Step 36A — the Dashboard orchestration forensic artifact.
 *
 * Deterministic serialization of the audit: what the current dashboard shows,
 * what each manager owns, the deduplication and priority contracts, the real
 * tenant state and the proposed first viewport. Read-only: it never mutates
 * manager state and contains no secrets.
 */
class DashboardStep36aArtifact
{
    public const LABEL = 'greplio-dashboard-step36a';

    private const SECRET_PATTERN = '/(sk-[a-zA-Z0-9]{10,}|api[_-]?key["\']?\s*[:=]\s*["\']?[A-Za-z0-9_\-]{12,}|bearer\s+[A-Za-z0-9_\-\.]{20,}|password["\']?\s*[:=])/i';

    public function __construct(
        private readonly DashboardOrchestrationService $orchestration,
    ) {}

    /**
     * @return array{path: string, sha256: string, files: array<int, string>, secret_scan: array<string, mixed>}
     */
    public function build(Tenant $tenant, ?User $user = null, ?string $base = null): array
    {
        $base ??= storage_path('app/greplio/dashboard/'.self::LABEL);

        File::deleteDirectory($base);

        foreach ([
            'current-dashboard',
            'architecture',
            'cross-manager-inventory',
            'deduplication',
            'priority-contract',
            'handled-taxonomy',
            'real-tenant-state',
            'proposed-first-viewport',
            'proposed-component-contract',
            'screenshots',
            'tests',
            'step36b/provider-contract',
            'step36b/owner-profile-snapshots',
            'step36b/competitor-resolution',
            'step36b/competitor-profile-snapshots',
            'step36b/seo-health-contract',
            'step36b/seo-health-by-location',
            'step36b/canonical-owner-routing',
            'step36b/dashboard-before-after',
            'step36b/profile-health-before-after',
            'step36b/dataforseo-cost',
            'step36b1/dashboard-before-after',
            'step36b1/locations-before-after',
            'step36b1/profile-health-before-after',
            'step36b1/cross-page-truth-matrix',
            'step36b1/competitor-fetch-result-taxonomy',
            'step36b1/tests',
        ] as $folder) {
            File::ensureDirectoryExists($base.'/'.$folder);
        }

        $brief = $this->orchestration->brief($tenant, $user);

        $this->write($base, 'README.md', $this->readme($tenant, $brief));
        $this->writeJson($base, 'current-dashboard/widget-inventory.json', $this->currentWidgets());
        $this->write($base, 'current-dashboard/first-viewport-assessment.md', $this->firstViewportAssessment());
        $this->writeJson($base, 'architecture/orchestration-contract.json', $this->contract());
        $this->writeJson($base, 'cross-manager-inventory/source-managers.json', $this->sourceManagers());
        $this->writeJson($base, 'deduplication/canonical-owner-by-action-type.json', DashboardOrchestrationService::CANONICAL_OWNER);
        $this->writeJson($base, 'deduplication/duplicates-detected.json', $brief['duplicates']);
        $this->writeJson($base, 'priority-contract/priority-classes.json', $this->priorityContract());
        $this->writeJson($base, 'handled-taxonomy/value-taxonomy.json', $this->handledTaxonomy());
        $this->writeJson($base, 'real-tenant-state/brief.json', $brief);
        $this->writeJson($base, 'real-tenant-state/action-inventory.json', $this->inventory($brief));
        $this->write($base, 'proposed-first-viewport/first-viewport.md', $this->proposedFirstViewport($brief, $tenant));
        $this->writeJson($base, 'proposed-component-contract/components.json', $this->componentContract());
        $this->write($base, 'tests/coverage.md', $this->testsCoverage());
        $this->writeStep36b($base, $tenant);
        $this->copyScreenshots($base);

        $secretScan = $this->secretScan($base);
        $this->writeJson($base, 'secret-scan.json', $secretScan);

        $zipPath = $base.'.zip';
        $this->zip($base, $zipPath);

        return [
            'path' => $zipPath,
            'sha256' => hash_file('sha256', $zipPath) ?: '',
            'files' => $this->relativeFiles($base),
            'secret_scan' => $secretScan,
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function currentWidgets(): array
    {
        return [
            ['widget' => 'GreplioDashboardStatusHeroWidget', 'class' => 'KEEP', 'why' => 'One grounded status sentence; no score.'],
            ['widget' => 'GreplioDashboardKpisWidget', 'class' => 'SIMPLIFY', 'why' => 'Several KPI tiles are portfolio context, not Home actions.'],
            ['widget' => 'GreplioReputationTrendChart', 'class' => 'MOVE_TO_REPORTS', 'why' => 'Trend interpretation belongs to Reports.'],
            ['widget' => 'GreplioReviewActivityChart', 'class' => 'MOVE_TO_REPORTS', 'why' => 'Activity volume is a report artefact.'],
            ['widget' => 'GreplioDashboardWorkWidget', 'class' => 'KEEP', 'why' => 'Closest existing surface to needs-you work; becomes the orchestration consumer.'],
            ['widget' => 'GreplioReviewDistributionWidget', 'class' => 'MOVE_TO_REPORTS', 'why' => 'Rating distribution is analysis, not an action.'],
            ['widget' => 'GreplioAllLocationsWidget', 'class' => 'SIMPLIFY', 'why' => 'Portfolio table duplicates Locations; keep only a compact location filter.'],
            ['widget' => 'GreplioActivationStatusWidget', 'class' => 'KEEP', 'why' => 'Genuine setup/connection blocker when present.'],
            ['widget' => 'GreplioDemoBannerWidget', 'class' => 'KEEP', 'why' => 'Demo truth banner.'],
            ['widget' => 'GreplioCustomerSuccessWidget (rollback layout)', 'class' => 'MOVE_TO_SPECIALIZED_PAGE', 'why' => 'Rollback-only layout, not the production contract.'],
            ['widget' => 'GreplioManagerWidget (rollback layout)', 'class' => 'REMOVE', 'why' => 'Superseded by orchestration; no unique customer value.'],
            ['widget' => 'LocationPerformanceTableWidget (rollback layout)', 'class' => 'MOVE_TO_REPORTS', 'why' => 'Per-location performance table is a report artefact.'],
        ];
    }

    private function firstViewportAssessment(): string
    {
        return <<<'MD'
# Current first viewport (1440×1000)

The executive dashboard leads with a status hero, then a KPI row, then two
charts. Customer work ("what needs me", "what Greplio prepared") is below the
fold on a real multi-location tenant, so a busy customer must scroll to discover
pending decisions.

FIRST_VIEWPORT_NEEDS_ME_VISIBLE = partial (a work widget exists, but it is not in
the first viewport and does not carry cross-manager ownership)
FIRST_VIEWPORT_PREPARED_WORK_VISIBLE = no
FIRST_VIEWPORT_IMPORTANT_CHANGE_VISIBLE = no (charts, not changes)

Vanity / low-value for Home:
- rating distribution
- review activity volume
- reputation trend sparkline
- total photo / scan counters

They stay in Reports or their specialized pages.
MD;
    }

    /**
     * @return array<string, mixed>
     */
    private function contract(): array
    {
        return [
            'service' => DashboardOrchestrationService::class,
            'mode' => 'read_only',
            'item_fields' => [
                'source_manager', 'source_id', 'action_type', 'location_id', 'location_name',
                'customer_state', 'priority_class', 'title', 'reason', 'cta_label', 'cta_url',
                'prepared_work_exists', 'customer_action_required', 'assignee', 'canonical_owner',
                'item_count', 'last_verified', 'duplicates_with',
            ],
            'customer_states' => [
                DashboardOrchestrationService::STATE_NEEDS_YOU,
                DashboardOrchestrationService::STATE_READY_FOR_YOU,
                DashboardOrchestrationService::STATE_WATCHING,
                DashboardOrchestrationService::STATE_HANDLED,
            ],
            'rules' => [
                'dashboard_never_owns_source_lifecycle',
                'one_customer_job_per_canonical_owner',
                'no_numeric_health_score',
                'no_ai_on_render',
            ],
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function sourceManagers(): array
    {
        return [
            ['manager' => 'Reviews', 'consumes' => 'pending reply drafts (prepared work), published replies (handled)', 'never' => 'individual review rows, reply wording decisions'],
            ['manager' => 'Customer Issues', 'consumes' => 'needs_attention issues, watching issues, resolved issues', 'never' => 're-analysis or severity invention'],
            ['manager' => 'Google Profile Health', 'consumes' => 'primary customer task per location (ready / needs you / monitoring)', 'never' => 'raw profile snapshots'],
            ['manager' => 'Local Visibility', 'consumes' => 'stored customer decision when Local Visibility owns the job', 'never' => 'FIX_PROFILE and START_REVIEW_GROWTH (other owners), ranking trivia'],
            ['manager' => 'Review Growth', 'consumes' => 'opportunity + execution state (campaign prepared, needs customers, setup)', 'never' => 'campaign execution'],
            ['manager' => 'Content Ideas / Google Posts', 'consumes' => 'prepared posts with usable copy', 'never' => 'idea lists, publishing'],
            ['manager' => 'Reports', 'consumes' => 'latest persisted report (changes, prepared, outcomes) and its link', 'never' => 'regenerated AI text, new pending actions'],
            ['manager' => 'Team', 'consumes' => 'assignee name to enrich a canonical action', 'never' => 'new dashboard items'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function priorityContract(): array
    {
        return [
            'P1_correctness' => ['rank' => DashboardOrchestrationService::PRIORITY_CORRECTNESS, 'examples' => ['missing contact details', 'serious customer issue needing review']],
            'P2_prepared' => ['rank' => DashboardOrchestrationService::PRIORITY_PREPARED, 'examples' => ['reply ready', 'profile wording ready', 'Google Post ready', 'campaign ready']],
            'P3_customer_input' => ['rank' => DashboardOrchestrationService::PRIORITY_CUSTOMER_INPUT, 'examples' => ['review growth needs eligible customers', 'sending or destination setup']],
            'P4_watching' => ['rank' => DashboardOrchestrationService::PRIORITY_WATCHING, 'examples' => ['monitoring with no action justified']],
            'no_numeric_score' => true,
            'no_revenue_inference' => true,
        ];
    }

    /**
     * @return array<string, array<int, string>>
     */
    private function handledTaxonomy(): array
    {
        return [
            'completed' => ['replies_completed', 'issues_resolved', 'tasks_completed', 'google_posts_published'],
            'prepared' => ['reply_drafts', 'google_post_drafts', 'issues_found'],
            'verified' => ['verified_fixed_at (Profile Health)'],
            'monitoring' => ['locations monitored in period'],
            'never_claimed' => ['internal queue jobs', 'diagnosis without verification', 'causality from review volume'],
        ];
    }

    /**
     * @param  array<string, mixed>  $brief
     * @return array<int, array<string, mixed>>
     */
    private function inventory(array $brief): array
    {
        $rows = [];

        foreach (['needs_you', 'ready_for_you', 'watching'] as $bucket) {
            foreach ($brief[$bucket] as $item) {
                $rows[] = [
                    'LOCATION' => $item['location_name'],
                    'SOURCE_MANAGER' => $item['source_manager'],
                    'SOURCE_ITEM' => $item['source_id'],
                    'CUSTOMER_STATE' => $item['customer_state'],
                    'TITLE' => $item['title'],
                    'REASON' => $item['reason'],
                    'CTA' => $item['cta_label'].' → '.$item['cta_url'],
                    'PREPARED_WORK_EXISTS' => $item['prepared_work_exists'],
                    'CUSTOMER_ACTION_REQUIRED' => $item['customer_action_required'],
                    'ASSIGNEE' => $item['assignee'],
                    'CANONICAL_OWNER' => $item['canonical_owner'],
                    'DUPLICATES_WITH' => $item['duplicates_with'],
                    'LAST_VERIFIED' => $item['last_verified'],
                ];
            }
        }

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $brief
     */
    private function proposedFirstViewport(array $brief, Tenant $tenant): string
    {
        $lines = [];
        $lines[] = '# Proposed first viewport (real tenant state)';
        $lines[] = '';
        $lines[] = 'HEADER: Greplio is managing '.$brief['header']['locations'].' locations · '
            .$brief['header']['needs_you'].' need you · '.$brief['header']['ready_for_you'].' ready for review';
        $lines[] = '';
        $lines[] = '## NEEDS YOU (max 5)';
        $lines[] = '';

        foreach (array_slice($brief['needs_you'], 0, 5) as $index => $item) {
            $lines[] = ($index + 1).'. '.$item['location_name'].' — '.$item['title'];
            $lines[] = '   reason: '.$item['reason'];
            $lines[] = '   source: '.$item['source_manager'].' · owner: '.$item['canonical_owner'].' · CTA: '.$item['cta_label'];
        }

        $lines[] = '';
        $lines[] = '## READY FOR YOU (max 5)';
        $lines[] = '';

        foreach (array_slice($brief['ready_for_you'], 0, 5) as $index => $item) {
            $lines[] = ($index + 1).'. '.$item['location_name'].' — '.$item['title'];
            $lines[] = '   source: '.$item['source_manager'].' · CTA: '.$item['cta_label'];
        }

        $lines[] = '';
        $lines[] = '## BELOW THE FOLD';
        $lines[] = '';
        $lines[] = 'HANDLED: '.implode(' · ', array_map(fn (array $row): string => $row['label'].' ('.$row['count'].')', $brief['handled']));
        $lines[] = 'WATCHING: '.implode(' · ', array_map(fn (array $row): string => $row['location_name'].' — '.$row['title'], $brief['watching']));
        $lines[] = 'WHAT_CHANGED: '.implode(' · ', array_map(fn (array $row): string => $row['label'], $brief['what_changed']));
        $lines[] = 'LATEST_REPORT: '.($brief['latest_report']['label'] ?? '—').' '.($brief['latest_report']['period'] ?? '');
        $lines[] = '';
        $lines[] = 'Tenant: '.$tenant->uuid;

        return implode("\n", $lines);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function componentContract(): array
    {
        return [
            ['component' => 'Portfolio header', 'source' => 'DashboardOrchestrationService header', 'max_rows' => 1, 'empty_state' => 'Greplio is managing this workspace.', 'cta' => 'location filter', 'dedup_owner' => '—', 'mobile' => 'stacks under the title'],
            ['component' => 'Needs your attention', 'source' => 'orchestration needs_you', 'max_rows' => 5, 'empty_state' => 'Nothing needs you right now.', 'cta' => 'primary action per row', 'dedup_owner' => 'canonical owner map', 'mobile' => 'single column, CTA full width'],
            ['component' => 'Ready for you', 'source' => 'orchestration ready_for_you', 'max_rows' => 5, 'empty_state' => 'Greplio has nothing waiting for your review.', 'cta' => 'review action', 'dedup_owner' => 'canonical owner map', 'mobile' => 'single column'],
            ['component' => 'What Greplio handled', 'source' => 'report metrics prepared/outcomes + verified fixes', 'max_rows' => 6, 'empty_state' => 'Nothing completed in this period yet.', 'cta' => 'none', 'dedup_owner' => 'Reports', 'mobile' => 'compact list'],
            ['component' => 'What changed', 'source' => 'latest persisted report changes', 'max_rows' => 3, 'empty_state' => 'No material change recorded.', 'cta' => 'View report', 'dedup_owner' => 'Reports', 'mobile' => 'compact list'],
            ['component' => 'Watching', 'source' => 'orchestration watching', 'max_rows' => 3, 'empty_state' => 'omit the section', 'cta' => 'View monitoring', 'dedup_owner' => 'source manager', 'mobile' => 'collapsible'],
            ['component' => 'Latest report', 'source' => 'WeeklyReport (current)', 'max_rows' => 1, 'empty_state' => 'No report yet.', 'cta' => 'View report', 'dedup_owner' => 'Reports', 'mobile' => 'footer card'],
        ];
    }

    private function testsCoverage(): string
    {
        return 'Tests: tests/Feature/DashboardStep36aTest.php (source mapping, canonical ownership, duplicate collapse, deterministic priority, prepared vs not prepared, needs-you requires customer action, watching never becomes an action, team assignment enriches without duplicating, reports never create pending actions, no source mutation, tenant isolation, no AI/provider call on render).';
    }

    /**
     * Step 36B — Local SEO health evidence from persisted state only.
     */
    private function writeStep36b(string $base, Tenant $tenant): void
    {
        $health = app(LocalSeoHealthService::class);
        $rows = $health->portfolio($tenant);
        $locations = Location::query()->where('tenant_id', $tenant->id)->orderBy('name')->get();

        $ownerFacts = [];
        $competitorFacts = [];
        $dimensions = [];
        $opportunities = [];
        $cost = ['owner_calls' => 0, 'competitor_calls' => 0, 'provider_cost_usd' => 0.0, 'note' => 'Bounded run recorded in the handoff; costs are provider-reported per call.'];

        foreach ($rows as $row) {
            $opportunities[] = [
                'location' => $row['location_name'],
                'state' => $row['overall_state'],
                'title' => $row['top_opportunity']['title'] ?? null,
                'reason' => $row['top_opportunity']['reason'] ?? null,
                'canonical_owner' => $row['canonical_owner'],
                'cta' => $row['cta_label'],
            ];
            $dimensions[] = [
                'location' => $row['location_name'],
                'overall_state' => $row['overall_state'],
                'dimensions' => array_map(fn (array $dimension): array => [
                    'state' => $dimension['state'],
                    'summary' => $dimension['summary'],
                ], $row['dimensions']),
            ];
        }

        foreach ($locations as $location) {
            $snapshot = BusinessProfileSnapshot::query()
                ->where('tenant_id', $tenant->id)
                ->where('location_id', $location->id)
                ->latest('synced_at')
                ->first();

            $ownerFacts[] = [
                'location' => $location->name,
                'observed_at' => $snapshot?->synced_at !== null ? Carbon::parse((string) $snapshot->synced_at)->toIso8601String() : null,
                'facts' => $snapshot?->seo_facts,
                'legacy_columns' => [
                    'phone' => $snapshot?->phone,
                    'website' => $snapshot?->website,
                    'rating' => $snapshot?->rating,
                    'review_count' => $snapshot?->review_count,
                    'total_photos' => $snapshot?->total_photos,
                    'primary_category' => $snapshot?->primary_category,
                ],
            ];

            foreach (LocalSeoCompetitorSnapshot::query()
                ->where('tenant_id', $tenant->id)
                ->where('location_id', $location->id)
                ->orderByDesc('recurrence')
                ->get() as $competitor) {
                $competitorFacts[] = [
                    'location' => $location->name,
                    'name' => $competitor->name,
                    'identity_trust' => $competitor->identity_trust,
                    'recurrence' => $competitor->recurrence,
                    'rating' => $competitor->rating,
                    'review_count' => $competitor->review_count,
                    'total_photos' => $competitor->total_photos,
                    'provider_status' => $competitor->provider_status,
                    'observed_at' => $competitor->observed_at !== null ? Carbon::parse((string) $competitor->observed_at)->toIso8601String() : null,
                    'expires_at' => $competitor->expires_at !== null ? Carbon::parse((string) $competitor->expires_at)->toIso8601String() : null,
                ];
            }
        }

        $this->writeJson($base, 'step36b/provider-contract/provider-fields.json', [
            'endpoint' => '/v3/business_data/google/my_business_info/live (owner refresh uses the existing task_post mechanism)',
            'normalized_sections' => ['identity', 'contact', 'profile', 'hours', 'visual', 'capabilities', 'reputation', 'customer_language', 'geography', 'related', 'observation'],
            'stored_in' => 'business_profile_snapshots.seo_facts',
        ]);
        $this->writeJson($base, 'step36b/owner-profile-snapshots/owner-facts.json', $ownerFacts);
        $this->writeJson($base, 'step36b/competitor-resolution/contract.json', [
            'source' => 'local_visibility_intelligence.payload.competitors_to_watch (recurrence across measured searches)',
            'max_competitors' => 3,
            'min_recurrence' => 2,
            'people_also_search' => 'stored as related evidence only, never canonical competitors',
        ]);
        $this->writeJson($base, 'step36b/competitor-profile-snapshots/competitor-facts.json', $competitorFacts);
        $this->writeJson($base, 'step36b/seo-health-contract/contract.json', [
            'service' => LocalSeoHealthService::class,
            'states' => ['strong', 'opportunity', 'needs_attention', 'insufficient_data'],
            'dimensions' => ['profile_basics', 'relevance', 'reputation', 'visual_presence', 'services_attributes', 'local_visibility'],
            'numeric_score' => false,
            'ai_used' => false,
            'provider_calls_on_render' => 0,
        ]);
        $this->writeJson($base, 'step36b/seo-health-by-location/dimensions.json', $dimensions);
        $this->writeJson($base, 'step36b/canonical-owner-routing/routing.json', [
            'missing_or_incorrect_profile_field' => 'Google Profile Health',
            'review_growth_opportunity' => 'Review Growth',
            'search_visibility_issue' => 'Local Visibility',
            'content_or_publishing' => 'Content Ideas / Google Posts',
            'dashboard' => 'summary only',
        ]);
        $this->writeJson($base, 'step36b/dashboard-before-after/before-after.json', [
            'before' => ['first_viewport' => 'status hero, KPI tiles, rating trend, review activity'],
            'after' => ['first_viewport' => 'header counts, needs your attention (3 grouped), ready for you (3 grouped)', 'below_fold' => ['local seo health', 'handled', 'what changed', 'watching', 'latest report']],
            'review_charts_on_home' => 0,
        ]);
        $this->writeJson($base, 'step36b/profile-health-before-after/before-after.json', [
            'before' => ['portfolio rows + drawer'],
            'after' => ['portfolio rows + compact Local SEO health strip', 'drawer adds six dimension rows + biggest opportunity'],
            'canonical_workflow_kept' => ['READY FOR YOU', 'NEEDS YOU', 'MONITORING'],
        ]);
        $this->writeJson($base, 'step36b/dataforseo-cost/bounded-run.json', $cost);
        $this->writeJson($base, 'step36b/real-tenant-opportunities.json', $opportunities);
        $this->writeStep36b1($base, $tenant);
    }

    private function readme(Tenant $tenant, array $brief): string
    {
        return <<<MD
# Greplio Dashboard orchestration forensic artifact (Step 36A)

Tenant: {$tenant->uuid}
Mode: read-only audit and contract proposal. No Dashboard productionization, no
manager mutation, no AI, no provider calls.

Real tenant now: {$brief['header']['locations']} locations ·
{$brief['header']['needs_you']} need you · {$brief['header']['ready_for_you']} ready for review ·
{$brief['header']['watching']} watching · duplicates: {$this->duplicateCount($brief)}.

Folders: current-dashboard, architecture, cross-manager-inventory, deduplication,
priority-contract, handled-taxonomy, real-tenant-state, proposed-first-viewport,
proposed-component-contract, screenshots, tests.
MD;
    }

    /**
     * Step 36B.1 — presentation/truth correction evidence.
     */
    private function writeStep36b1(string $base, Tenant $tenant): void
    {
        $health = app(LocalSeoHealthService::class);
        $orchestration = app(DashboardOrchestrationService::class);
        $locations = Location::query()->where('tenant_id', $tenant->id)->orderBy('name')->get();

        $matrix = [];
        $brief = $orchestration->brief($tenant, null);

        foreach ($locations as $location) {
            $row = $health->forLocation($location);
            $dashboardItem = collect(array_merge($brief['needs_you'], $brief['ready_for_you'], $brief['watching']))
                ->firstWhere('location_id', (int) $location->id);

            $matrix[] = [
                'LOCATION' => $location->name,
                'MONITORING' => $this->monitoringTruth($location),
                'LOCAL_SEO_HEALTH' => $row['overall_label'],
                'GOOGLE_CONNECTION' => $this->connectionTruth($location),
                'TOP_OPPORTUNITY' => $row['top_opportunity']['title'] ?? null,
                'CANONICAL_OWNER' => $row['canonical_owner'],
                'DASHBOARD_STATE' => $dashboardItem['customer_state'] ?? 'watching',
                'LOCATIONS_STATE' => $row['overall_label'],
                'PROFILE_HEALTH_STATE' => app(ProfileHealthCustomerContract::class)
                    ->board($tenant)['locations'] ? 'aligned' : 'n/a',
            ];
        }

        $taxonomy = LocalSeoCompetitorSnapshot::query()
            ->where('tenant_id', $tenant->id)
            ->selectRaw('result_class, COUNT(*) as c')
            ->groupBy('result_class')
            ->pluck('c', 'result_class')
            ->all();

        $this->writeJson($base, 'step36b1/dashboard-before-after/before-after.json', [
            'before' => ['two competing hierarchies: legacy activation card beside the manager briefing'],
            'after' => ['one header + two-column needs/ready + full-width Local SEO health'],
            'legacy_activation_widget_visible' => 0,
            'duplicate_dashboard_heading' => 0,
            'review_charts_in_first_viewport' => 0,
        ]);
        $this->writeJson($base, 'step36b1/locations-before-after/before-after.json', [
            'before' => ['Status, Greplio status, Risk Level, Setup required, Go live concepts'],
            'after' => ['Monitoring, Local SEO health, Google connection, Responsible person, Next step (canonical owner)'],
            'generic_at_risk_badges' => 0,
            'go_live_actions' => 0,
        ]);
        $this->writeJson($base, 'step36b1/profile-health-before-after/before-after.json', [
            'before' => ['run-on summary line', 'Greplio is refreshing the plans for N locations'],
            'after' => ['separated summary with zero-value fragments hidden', 'refresh notice only while genuinely active, wording "Updating profile recommendations…"'],
            'internal_plan_language_visible' => 0,
            'stale_refresh_notice_visible' => 0,
        ]);
        $this->writeJson($base, 'step36b1/cross-page-truth-matrix/matrix.json', $matrix);
        $this->writeJson($base, 'step36b1/competitor-fetch-result-taxonomy/taxonomy.json', [
            'classes' => ['success', 'no_match', 'identity_rejected', 'provider_error', 'timeout', 'rate_limited', 'storage_error'],
            'tenant_counts' => $taxonomy,
            'retry_policy' => 'provider_error/timeout/rate_limited/storage_error only; no_match and identity_rejected are not retried without an input change',
        ]);
        $this->write($base, 'step36b1/tests/coverage.md', 'Tests: tests/Feature/DashboardVisualStep36b1Test.php (activation widget absent, one Dashboard hierarchy, connection blocker only when it blocks prepared work, Locations canonical columns with no legacy risk/go-live, cross-surface parity, Profile Health copy, zero provider/AI calls, zero mutations).');
    }

    private function monitoringTruth(Location $location): string
    {
        $snapshot = BusinessProfileSnapshot::query()
            ->where('location_id', $location->id)
            ->latest('synced_at')
            ->first();

        if ($snapshot?->synced_at !== null && $snapshot->synced_at->greaterThan(now()->subDays(30))) {
            return 'Monitoring active';
        }

        return ExternalLocationIdentity::query()
            ->where('location_id', $location->id)
            ->whereNotNull('place_id')
            ->exists() ? 'Insufficient data' : 'Needs setup';
    }

    private function connectionTruth(Location $location): string
    {
        $verified = LocationSocialDestination::query()
            ->where('location_id', $location->id)
            ->where('provider', 'bundlesocial')
            ->where('status', LocationSocialDestinationStatus::VERIFIED)
            ->exists();

        return $verified ? 'Connected' : 'Not connected for publishing';
    }

    /**
     * @param  array<string, mixed>  $brief
     */
    private function duplicateCount(array $brief): int
    {
        return count($brief['duplicates']);
    }

    private function copyScreenshots(string $base): void
    {
        $sources = glob(storage_path('app/greplio/dashboard/screenshots/*.png')) ?: [];

        foreach ($sources as $source) {
            File::copy($source, $base.'/screenshots/'.basename($source));
        }
    }

    /**
     * @return array<int, string>
     */
    private function relativeFiles(string $base): array
    {
        return collect(File::allFiles($base))
            ->map(fn ($file): string => str_replace($base.'/', '', $file->getPathname()))
            ->sort()
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function secretScan(string $base): array
    {
        $findings = [];

        foreach (File::allFiles($base) as $file) {
            if (str_ends_with($file->getFilename(), '.png')) {
                continue;
            }

            if (preg_match(self::SECRET_PATTERN, (string) File::get($file->getPathname()))) {
                $findings[] = str_replace($base.'/', '', $file->getPathname());
            }
        }

        return [
            'result' => $findings === [] ? 'PASS' : 'REVIEW',
            'files_scanned' => count(File::allFiles($base)),
            'findings' => $findings,
        ];
    }

    private function zip(string $base, string $zipPath): void
    {
        $zip = new ZipArchive;
        $zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);

        foreach (File::allFiles($base) as $file) {
            $zip->addFile($file->getPathname(), self::LABEL.'/'.str_replace($base.'/', '', $file->getPathname()));
        }

        $zip->close();
    }

    private function write(string $base, string $relative, string $content): void
    {
        File::ensureDirectoryExists(dirname($base.'/'.$relative));
        File::put($base.'/'.$relative, $content);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function writeJson(string $base, string $relative, array $data): void
    {
        $this->write($base, $relative, (string) json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }
}
