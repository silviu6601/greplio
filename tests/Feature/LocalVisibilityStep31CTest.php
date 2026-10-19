<?php

namespace Tests\Feature;

use App\Constants\GreplioLocalVisibilityActionKind;
use App\Constants\GreplioLocalVisibilityCustomerStatus;
use App\Constants\GreplioLocalVisibilitySystemAction;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\LocalVisibility;
use App\Http\Controllers\Greplio\LocalVisibilityActionManagerArchiveDownloadController;
use App\Models\BusinessProfileSnapshot;
use App\Models\LocalVisibilityIntelligence;
use App\Models\Location;
use App\Models\LocationVisibilitySnapshot;
use App\Models\LocationVisibilityTerm;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\Forensics\LocalVisibilityStep31cArtifact;
use App\Services\Greplio\LocalVisibility\LocalVisibilityIntelligenceEngine;
use App\Services\Greplio\LocalVisibility\LocalVisibilityLocationTruthService;
use App\Services\Greplio\LocalVisibility\LocalVisibilityMetricsService;
use App\Services\Greplio\LocalVisibility\LocalVisibilityPortfolioService;
use App\Services\Greplio\LocalVisibility\LocalVisibilitySearchQuality;
use App\Services\TenantPermissionService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use ZipArchive;

/**
 * Step 31C — deterministic action intelligence: stale context invalidation,
 * tracked-search quality, the system/business action split and artifact
 * security. No provider and no AI call is made by these tests.
 */
class LocalVisibilityStep31CTest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Http::fake();
    }

    public function test_a_repaired_search_set_invalidates_stale_stored_intelligence(): void
    {
        [$tenant, $user] = $this->actor();
        $location = $this->location($tenant, 'Berăria Veche', 'Iași', 47.1814853, 27.5722627);
        $this->profile($location, 'restaurant', 'Strada Sărărie 212, 700452 Iași');
        $term = $this->term($location, 'restaurant iasi', LocationVisibilityTerm::SOURCE_GREPLIO_PRIMARY_CATEGORY);

        foreach ([3, 4, 3] as $position) {
            $this->snapshot($location, $term, $position);
            $this->snapshot($location, $term, $position, market: true);
        }

        /*
         * The stored analysis was produced before the searched market was
         * repaired (Miami → Iași): its fingerprint no longer matches.
         */
        $stored = $this->storedIntelligence($location, [
            'headline' => 'No measured visibility for restaurant miami near your business.',
            'what_i_found' => ['In 3 sampled results for the active search "restaurant miami" you were not found.'],
            'biggest_opportunity' => 'Appearing in sampled local results for restaurant miami.',
        ], str_repeat('a', 64));

        $engine = app(LocalVisibilityIntelligenceEngine::class);
        $metrics = app(LocalVisibilityMetricsService::class)->forLocation($location);

        $this->assertSame(LocalVisibilityIntelligenceEngine::STATE_STALE, $engine->storedState($location, $metrics));
        $this->assertNull($engine->currentPayload($location, $metrics));

        $row = app(LocalVisibilityPortfolioService::class)->row($location, $tenant);

        $this->assertSame(LocalVisibilityIntelligenceEngine::STATE_STALE, $row['intelligence_state']);
        $this->assertNull($row['headline']);
        /*
         * Step 31C — a measured location is never told "not enough data" just
         * because the stored analysis is stale: deterministic facts take over.
         */
        $this->assertNotSame([], $row['what_i_found']);
        $this->assertStringContainsString('Near your business', implode(' ', $row['what_i_found']));
        $this->assertStringNotContainsString('Not enough data yet', implode(' ', $row['what_i_found']));
        $this->assertNull($row['what_it_means']);
        $this->assertStringNotContainsStringIgnoringCase('miami', (string) json_encode($row));

        /* A context change of the geography alone invalidates it too. */
        $stored->update(['context_fingerprint' => $engine->fingerprint($metrics)]);
        $this->assertSame(LocalVisibilityIntelligenceEngine::STATE_CURRENT, $engine->storedState($location, $metrics));

        $location->forceFill(['city' => 'Bucharest'])->save();
        $moved = $location->refresh();
        $this->assertSame(LocalVisibilityLocationTruthService::STATE_CONFLICT, app(LocalVisibilityLocationTruthService::class)->forLocation($moved)['state']);
        $this->assertSame(
            LocalVisibilityIntelligenceEngine::STATE_STALE,
            $engine->storedState($moved, app(LocalVisibilityMetricsService::class)->forLocation($moved)),
        );

        $this->assertNotNull($user);
    }

    public function test_a_malformed_tracked_search_is_rejected_and_never_becomes_a_customer_opportunity(): void
    {
        [$tenant] = $this->actor();
        $location = $this->location($tenant, 'Dental Clinic Demo Postify', 'Iași', 47.1585, 27.6014);
        $this->profile($location, 'dental clinic', 'Strada Palas 7, 700032 Iași');

        $good = $this->term($location, 'dental clinic iasi', LocationVisibilityTerm::SOURCE_GREPLIO_PRIMARY_CATEGORY);
        $bad = $this->term($location, 'dental dental clinic iași', LocationVisibilityTerm::SOURCE_LOCATION_NAME);

        foreach ([2, 3, 2] as $position) {
            $this->snapshot($location, $good, $position);
        }
        $this->snapshot($location, $bad, 4);

        $quality = app(LocalVisibilitySearchQuality::class);
        $badAudit = $quality->auditTerm($location, 'dental dental clinic iași', LocationVisibilityTerm::SOURCE_LOCATION_NAME);

        $this->assertFalse($badAudit['ok']);
        $this->assertContains(LocalVisibilitySearchQuality::REASON_DUPLICATED_WORDS, $badAudit['reasons']);
        $this->assertTrue($quality->auditTerm($location, 'dental clinic iasi', LocationVisibilityTerm::SOURCE_GREPLIO_PRIMARY_CATEGORY)['ok']);
        /* Stale market and internal wording are rejected deterministically. */
        $this->assertContains(
            LocalVisibilitySearchQuality::REASON_STALE_GEOGRAPHY,
            $quality->auditTerm($location, 'dental clinic new york', LocationVisibilityTerm::SOURCE_GREPLIO_PRIMARY_CATEGORY)['reasons'],
        );
        $this->assertContains(
            LocalVisibilitySearchQuality::REASON_INTERNAL_WORDING,
            $quality->auditTerm($location, 'dataforseo test iasi', LocationVisibilityTerm::SOURCE_GREPLIO_PRIMARY_CATEGORY)['reasons'],
        );
        $this->assertContains(
            LocalVisibilitySearchQuality::REASON_EMPTY_PHRASE,
            $quality->auditTerm($location, 'iasi', LocationVisibilityTerm::SOURCE_GREPLIO_PRIMARY_CATEGORY)['reasons'],
        );
        $this->assertContains(
            LocalVisibilitySearchQuality::REASON_MANGLED_GEOGRAPHY,
            $quality->auditTerm($location, 'restaurant ia i', LocationVisibilityTerm::SOURCE_GREPLIO_PRIMARY_CATEGORY)['reasons'],
        );

        $audit = $quality->auditLocation($location);
        $this->assertSame(['dental clinic iasi'], array_column($audit['valid'], 'term'));
        $this->assertSame(['dental dental clinic iași'], array_column($audit['rejected'], 'term'));
        $this->assertSame([], $audit['proposed'] === [] ? [] : array_intersect(array_column($audit['proposed'], 'term'), ['dental dental clinic iași']));

        $row = app(LocalVisibilityPortfolioService::class)->row($location, $tenant);

        $this->assertSame(['dental clinic iasi'], array_column($row['searches'], 'term'));
        /* Step 31C.1 — the customer sees monitoring; the repair is secondary. */
        $this->assertSame(GreplioLocalVisibilityActionKind::MONITORING, $row['next_step']['kind']);
        $this->assertSame(GreplioLocalVisibilityCustomerStatus::GATHERING_DATA, $row['customer_status']);
        $this->assertSame('Nothing to change yet', $row['primary_customer_message']);
        $this->assertNull($row['next_step']['system_action']);
        $this->assertSame(
            [GreplioLocalVisibilitySystemAction::REPLACE_BAD_TRACKED_SEARCH],
            array_slice(array_column($row['system_work'], 'action'), 0, 1),
        );
        $this->assertStringContainsString('gathering', mb_strtolower((string) $row['secondary_greplio_status']));
        /* The retired phrase is gone from the whole customer-side contract. */
        $this->assertStringNotContainsString('dental dental', (string) json_encode($row));
        $this->assertNull($row['next_step']['url']);
    }

    public function test_measurement_maintenance_is_greplio_work_and_never_a_customer_task(): void
    {
        [$tenant, $user] = $this->actor();
        $location = $this->location($tenant, 'Thin Location', 'Iași', 47.1585, 27.6014);
        $this->profile($location, 'restaurant', 'Strada Palas 7, 700032 Iași');
        $term = $this->term($location, 'restaurant iasi', LocationVisibilityTerm::SOURCE_GREPLIO_PRIMARY_CATEGORY);
        $this->snapshot($location, $term, 5);

        $row = app(LocalVisibilityPortfolioService::class)->row($location, $tenant);

        $this->assertSame(GreplioLocalVisibilityActionKind::MONITORING, $row['next_step']['kind']);
        $this->assertNull($row['next_step']['customer_action']);
        $this->assertNull($row['next_step']['url']);
        $this->assertSame('Nothing to change yet', $row['next_step']['title']);
        $this->assertSame(GreplioLocalVisibilityCustomerStatus::GATHERING_DATA, $row['customer_status']);
        $this->assertSame('Greplio is gathering the measurements it needs automatically.', $row['secondary_greplio_status']);
        $this->assertContains(
            GreplioLocalVisibilitySystemAction::WAIT_FOR_MORE_DATA,
            array_column($row['system_work'], 'action'),
        );

        /* The footer therefore offers Close only for Greplio-owned work. */
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        $footer = Livewire::test(LocalVisibility::class)
            ->mountAction('reviewLocation', ['locationId' => $location->id])
            ->assertMountedActionModalSee('Nothing to change yet')
            ->assertMountedActionModalSee('Greplio is gathering the measurements it needs automatically.')
            ->assertMountedActionModalDontSee('Refresh measurements');

        $html = $footer->getMountedActionModalHtml();
        $this->assertStringContainsString('Close', $html);
        $this->assertGreaterThanOrEqual(1, substr_count($html, 'fi-modal-footer'));
    }

    public function test_the_drawer_footer_offers_a_call_to_action_only_for_a_real_business_action(): void
    {
        [$tenant, $user] = $this->actor();

        $conflicted = $this->location($tenant, 'Conflicted Location', 'Miami', 47.1814853, 27.5722627);
        $this->profile($conflicted, 'restaurant', 'Strada Sărărie 212, 700452 Iași');

        $row = app(LocalVisibilityPortfolioService::class)->row($conflicted, $tenant);

        $this->assertSame('LOCATION_REVIEW', $row['next_step']['action_type']);
        $this->assertSame(GreplioLocalVisibilityActionKind::CUSTOMER_BUSINESS_ACTION, $row['next_step']['kind']);
        $this->assertSame('LOCATION_REVIEW', $row['next_step']['customer_action']);
        $this->assertNotNull($row['next_step']['url']);

        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        $html = Livewire::test(LocalVisibility::class)
            ->mountAction('reviewLocation', ['locationId' => $conflicted->id])
            ->getMountedActionModalHtml();

        $this->assertStringContainsString('Review location information', $html);
        /* The only customer business action carries the footer call to action. */
        $this->assertStringContainsString(e((string) $row['next_step']['url']), $html);
    }

    public function test_the_action_artifact_is_complete_hashed_and_secret_clean(): void
    {
        [$tenant] = $this->actor();
        $location = $this->location($tenant, 'Rooftop Bars NYC', 'New York', 40.7128, -74.0060);
        $this->profile($location, 'bar', '1 Main St, New York');

        $base = storage_path('app/greplio/local-visibility-step31c-test');
        $run = [
            'step' => '31C',
            'generated_at' => now()->toIso8601String(),
            'tenant' => ['id' => (int) $tenant->id, 'uuid' => (string) $tenant->uuid, 'name' => (string) $tenant->name],
            'provider' => ['prompt_version' => 'test', 'playbook_version' => 'test', 'provider' => 'deepseek', 'model' => 'deepseek-v4-pro'],
            'locations' => [[
                'location_id' => (int) $location->id,
                'location_name' => 'Rooftop Bars NYC',
                'status' => 'ok',
                'ai_calls' => 1,
                'raw_output' => '{"decision":"NO_ACTION_MONITOR"}',
                'context_fingerprint' => str_repeat('c', 64),
                'payload' => [
                    'decision' => 'NO_ACTION_MONITOR',
                    'headline' => 'Nothing to change yet.',
                    'plain_language_problem' => 'The sample is still small.',
                    'evidence' => ['Sampled position 2 near your business.'],
                    'recommended_experiment' => ['action_type' => 'NONE', 'capability' => 'NO_ACTION', 'title' => 'Nothing to change yet', 'why_now' => 'Small sample.'],
                    'greplio_doing_now' => [],
                    'needs_customer' => false,
                    'verification_plan' => ['recheck_after_cycles' => 1, 'what_will_be_compared' => 'next weekly measurements', 'baseline_summary' => 'today'],
                    'confidence_state' => 'EARLY_SIGNAL',
                ],
                'system_work' => [],
                'would_prepare' => ['target' => 'NO_ACTION', 'value' => null],
                'lifecycle_state' => 'GREPLIO_MONITORING',
                'usage' => ['input_tokens' => 10, 'output_tokens' => 5, 'reasoning_tokens' => 2, 'latency_ms' => 100],
                'errors' => [],
                'next_step_kind' => 'SYSTEM_ACTION',
                'system_action' => 'WAIT_FOR_MORE_DATA',
                'search_quality_audit' => ['limit' => 5, 'valid' => ['bar new york'], 'rejected' => [], 'proposed_replacements' => []],
                'customer_status' => 'GATHERING_DATA',
                'business_decision' => 'NO_ACTION_MONITOR',
                'business_action' => null,
                'primary_customer_message' => 'Nothing to do right now',
                'secondary_greplio_status' => 'Greplio is gathering more data.',
                'customer_next_step' => ['title' => 'Nothing to do right now', 'why' => 'Gathering data.', 'url' => null],
                'action_before' => ['decision' => 'NO_ACTION_MONITOR', 'action_type' => 'NONE', 'title' => null, 'target' => ['target' => 'NO_ACTION', 'value' => null]],
                'action_after' => null,
                'action_relevance' => null,
                'production' => ['persisted' => false],
                'measured_problem' => 'Weakest measured search: "bar new york". Near your business: Strong.',
                'evidence' => [
                    'location' => ['id' => (int) $location->id, 'name' => 'Rooftop Bars NYC', 'city' => 'New York'],
                    'visibility' => ['near_state' => 'Strong', 'area_state' => 'Mixed', 'trend' => 'Stable', 'observations' => 6, 'searches' => [], 'competitors' => [], 'next_step_title' => 'Greplio is gathering more data.'],
                    'search_quality' => ['limit' => 5, 'tracked' => 1, 'valid' => ['bar new york'], 'rejected' => [], 'proposed_replacements' => []],
                    'profile' => ['open_issues' => []],
                    'reputation' => ['rating' => 4.6, 'review_count' => 120],
                    'content' => ['recent_ideas' => []],
                    'workflow' => ['action_underway' => false],
                ],
            ]],
            'totals' => ['locations' => 1, 'ai_calls' => 1, 'input_tokens' => 10, 'output_tokens' => 5, 'estimated_cost_usd' => null],
        ];

        $built = app(LocalVisibilityStep31cArtifact::class)->build($run, $base);

        foreach ([
            'README.md',
            'MANIFEST.json',
            'SHA256SUMS',
            'secret-scan.json',
            'current/current-customer-actions.json',
            'current/screenshots-summary.md',
            'current/proposed-customer-copy.json',
            'current/customer-action-before-after.json',
            'analysis/action-relevance-audit.json',
            'analysis/action-relevance-human-readable.md',
            'analysis/shadow-vs-production.md',
            'analysis/customer-value-summary.md',
            'production/canonical-decisions.json',
            'production/targets.json',
            'production/fingerprint-state.json',
            'production/verification-contract.json',
            'production/real-tenant-five-locations.json',
            'search-quality/tracked-search-audit.json',
            'search-quality/rejected-terms.json',
            'search-quality/proposed-repaired-sets.json',
            'prompt/role.md',
            'prompt/prompt.md',
            'prompt/schema.json',
            'prompt/playbook.json',
            'vnext/parsed-decisions.json',
            'vnext/five-location-report.md',
            'analysis/current-vs-action-manager.md',
            'analysis/maintenance-vs-business-action.md',
            'analysis/grounding-audit.md',
            'analysis/causation-audit.md',
            'analysis/stale-context-invalidation.md',
            'analysis/proposed-Step31D-UX.md',
        ] as $file) {
            $this->assertFileExists($base.'/'.$file, $file.' is missing from the artifact.');
        }

        $this->assertTrue($built['secret_scan']['clean']);
        $this->assertSame(hash_file('sha256', $built['path']), $built['sha256']);

        $sums = [];
        foreach (File::allFiles($base) as $file) {
            if ($file->getFilename() === 'SHA256SUMS') {
                continue;
            }
            $sums[] = hash_file('sha256', $file->getPathname()).'  '.str_replace($base.'/', '', $file->getPathname());
        }
        sort($sums);
        $this->assertSame(implode("\n", $sums)."\n", (string) File::get($base.'/SHA256SUMS'));

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($built['path']) === true);
        $this->assertNotFalse($zip->locateName(basename($base).'/SHA256SUMS'));
        $zip->close();

        File::deleteDirectory($base);
        File::delete($built['path']);
    }

    public function test_the_action_artifact_route_is_restricted_to_the_tenant_admin(): void
    {
        $this->withExceptionHandling();

        $archivePath = storage_path('app/greplio/local-visibility-test/action-download.zip');
        File::ensureDirectoryExists(dirname($archivePath));
        File::put($archivePath, "PK\x03\x04 step31c test archive payload");

        config()->set('services.greplio.local_visibility_action_manager_archive_path', $archivePath);

        $tenant = $this->createTenant();
        $admin = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $admin, TenancyPermissionConstants::ROLE_ADMIN);

        $response = $this->actingAs($admin)->get(route('dashboard.local-visibility-action-archive.download', $tenant));
        $response->assertOk();
        $response->assertHeader('content-type', 'application/zip');

        $otherTenant = $this->createTenant();
        $otherAdmin = $this->createUser($otherTenant);
        app(TenantPermissionService::class)->assignTenantUserRole($otherTenant, $otherAdmin, TenancyPermissionConstants::ROLE_ADMIN);

        $this->actingAs($otherAdmin)
            ->get(route('dashboard.local-visibility-action-archive.download', $tenant))
            ->assertForbidden();

        auth()->logout();
        $this->get(route('dashboard.local-visibility-action-archive.download', $tenant))->assertRedirect();

        config()->set('services.greplio.local_visibility_action_manager_archive_path', null);
        $this->assertStringContainsString(
            'local-visibility/'.LocalVisibilityActionManagerArchiveDownloadController::ARCHIVE_LABEL.'.zip',
            LocalVisibilityActionManagerArchiveDownloadController::archivePath(),
        );

        File::deleteDirectory(storage_path('app/greplio/local-visibility-test'));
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

    private function location(Tenant $tenant, string $name, string $city, float $latitude, float $longitude): Location
    {
        return Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => $name,
            'city' => $city,
            'state' => 'IS',
            'country' => 'RO',
            'latitude' => $latitude,
            'longitude' => $longitude,
        ]);
    }

    private function profile(Location $location, string $category, string $address): BusinessProfileSnapshot
    {
        return BusinessProfileSnapshot::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'business_name' => (string) $location->name,
            'primary_category' => $category,
            'address' => $address,
            'phone' => '+40 232 000 000',
            'website' => 'https://example.test',
            'rating' => 4.6,
            'review_count' => 120,
            'is_claimed' => true,
            'synced_at' => now(),
        ]);
    }

    private function term(Location $location, string $term, string $sourceType, bool $active = true): LocationVisibilityTerm
    {
        return LocationVisibilityTerm::query()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'term' => $term,
            'source_type' => $sourceType,
            'is_active' => $active,
            'metadata' => ['provenance' => 'test fixture', 'intent_class' => 'category_specific'],
        ]);
    }

    private function snapshot(Location $location, LocationVisibilityTerm $term, int $position, bool $market = false): LocationVisibilitySnapshot
    {
        return LocationVisibilitySnapshot::query()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'tracked_term_id' => $term->id,
            'searched_at' => now(),
            'search_origin_latitude' => $market ? null : (float) $location->latitude,
            'search_origin_longitude' => $market ? null : (float) $location->longitude,
            'search_origin_label' => $market ? 'market_reference:location_name:Market' : 'near_premises:location_coordinate',
            'provider' => 'dataforseo',
            'target_found' => true,
            'target_position' => $position,
            'result_count' => 10,
            'provider_cost' => 0.002,
            'status' => 'success',
        ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function storedIntelligence(Location $location, array $payload, string $fingerprint): LocalVisibilityIntelligence
    {
        return LocalVisibilityIntelligence::query()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'prompt_version' => LocalVisibilityIntelligenceEngine::PROMPT_VERSION,
            'context_fingerprint' => $fingerprint,
            'status' => LocalVisibilityIntelligenceEngine::STATUS_OK,
            'payload' => $payload,
            'raw' => $payload,
            'generated_at' => now()->subDay(),
        ]);
    }
}
