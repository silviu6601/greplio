<?php

namespace Tests\Feature;

use App\Constants\AgencyRole;
use App\Constants\GreplioActionType;
use App\Constants\GreplioAutonomyMode;
use App\Constants\GreplioCapability;
use App\Constants\GreplioExecutionDecision;
use App\Constants\GreplioTrustEventType;
use App\Constants\LocationStatus;
use App\Constants\TenancyPermissionConstants;
use App\Models\AgencyAccount;
use App\Models\AgencyTenant;
use App\Models\AgencyUserAssignment;
use App\Models\BusinessIssue;
use App\Models\GreplioAutonomyPolicy;
use App\Models\Location;
use App\Models\Plan;
use App\Models\Product;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\Agency\AgencyAccessService;
use App\Services\Greplio\Agency\AgencyProvisioningService;
use App\Services\Greplio\Agency\AgencyRelationshipService;
use App\Services\Greplio\Agency\GreplioAgencyReportService;
use App\Services\Greplio\Agency\ManagementTemplateService;
use App\Services\Greplio\Autonomy\GreplioAutonomyPolicyService;
use App\Services\Greplio\Billing\GreplioCommercialAuditService;
use App\Services\Greplio\Billing\GreplioCommercialReadinessService;
use App\Services\Greplio\Billing\GreplioEntitlementService;
use App\Services\Greplio\Billing\LocationEntitlementService;
use App\Services\Greplio\GoLive\GreplioBulkLocationImportService;
use App\Services\Greplio\GreplioNextBestActionService;
use App\Services\Greplio\Portfolio\GreplioPortfolioOperatingCycleService;
use App\Services\TenantPermissionService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;

/**
 * Step 18A — Commercial packaging + entitlements + self-service agency V1.
 *
 * Covers plan->capability resolution, boolean/capacity split, deployment/
 * customer/domain layers, subscription/trial/grace semantics, webhook
 * idempotent sync, location + agency client capacity, downgrade safety,
 * premium execution gating (autonomy/visibility/portfolio/NBA/templates),
 * white-label fallback, and bounded 100-tenant resolution. No live payment
 * provider calls.
 */
class GreplioCommercialEntitlementStep18ATest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('greplio-entitlements.dev_unlock_all', false);
        config()->set('services.greplio.review_growth.enabled', true);
        config()->set('services.greplio.local_visibility.enabled', true);
        Http::preventStrayRequests();
        Mail::fake();
    }

    private function adminFor(Tenant $tenant): User
    {
        $user = User::factory()->create();
        $tenant->users()->attach($user);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);

        return $user;
    }

    private function location(Tenant $tenant, string $name = 'Venue'): Location
    {
        return Location::factory()->create(['tenant_id' => $tenant->id, 'name' => $name, 'status' => LocationStatus::ACTIVE]);
    }

    /**
     * @param  array<int, string>  $capabilities
     */
    private function bundle(string $slug, int $maxLocations, array $capabilities = [], bool $unlimited = false): Plan
    {
        $product = Product::factory()->create([
            'slug' => $slug,
            'name' => 'Plan '.$slug,
            'metadata' => $unlimited ? ['enterprise' => true] : ['max_locations' => (string) $maxLocations],
        ]);
        $plan = Plan::factory()->create([
            'slug' => $slug.'-monthly',
            'product_id' => $product->id,
            'is_active' => true,
        ]);
        config()->set('greplio-entitlements.bundles.'.$slug, [
            'capabilities' => $capabilities,
            'limits' => $unlimited ? [] : ['max_locations' => $maxLocations],
        ]);

        return $plan;
    }

    private function subscribe(Tenant $tenant, User $user, Plan $plan, array $overrides = []): Subscription
    {
        return Subscription::factory()->create(array_merge([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'plan_id' => $plan->id,
            'status' => 'active',
            'ends_at' => now()->addDays(30),
            'trial_ends_at' => null,
            'type' => 'payment_provider_managed',
        ], $overrides));
    }

    private function coreBundle(): Plan
    {
        return $this->bundle('t-core-'.$this->uniq(), 5, [], false);
    }

    private function premiumBundle(array $capabilities = []): Plan
    {
        return $this->bundle('t-premium-'.$this->uniq(), 30, array_values(array_unique(array_merge([
            GreplioCapability::REVIEW_GROWTH,
            GreplioCapability::AUTONOMY,
            GreplioCapability::LOCAL_VISIBILITY,
            GreplioCapability::OUTCOME_INTELLIGENCE,
            GreplioCapability::COMPETITIVE_GROWTH,
            GreplioCapability::MULTI_SOURCE_REPUTATION,
        ], $capabilities))), false);
    }

    private static int $seq = 0;

    private function uniq(): string
    {
        self::$seq++;

        return (string) self::$seq;
    }

    public function test_plan_resolves_capabilities_and_unknown_plan_is_safe(): void
    {
        $tenant = $this->createTenant();
        $admin = $this->adminFor($tenant);
        $plan = $this->premiumBundle([GreplioCapability::CUSTOMER_DATA_INGESTION]);
        $this->subscribe($tenant, $admin, $plan);

        $entitlement = app(GreplioEntitlementService::class)->resolve($tenant);

        $this->assertTrue($entitlement['plan_resolved']);
        $this->assertSame($plan->product->slug, $entitlement['plan_key']);
        $this->assertTrue($entitlement['capabilities'] !== []);
        $this->assertContains(GreplioCapability::AUTONOMY, $entitlement['capabilities']);
        $this->assertContains(GreplioCapability::CUSTOMER_DATA_INGESTION, $entitlement['capabilities']);

        $other = $this->createTenant();
        $this->adminFor($other);
        $unknown = app(GreplioEntitlementService::class)->resolve($other);
        $this->assertFalse($unknown['plan_resolved']);
        $this->assertSame('legacy_unresolved', $unknown['enforcement']);
        $this->assertTrue(app(GreplioEntitlementService::class)->canUse($other, GreplioCapability::AUTONOMY));
    }

    public function test_boolean_features_and_finite_capacity_limits(): void
    {
        $tenant = $this->createTenant();
        $admin = $this->adminFor($tenant);
        $plan = $this->bundle('t-bool-'.$this->uniq(), 3, [GreplioCapability::REVIEW_GROWTH]);
        $this->subscribe($tenant, $admin, $plan);

        $service = app(GreplioEntitlementService::class);
        $this->assertTrue($service->canUse($tenant, GreplioCapability::REVIEW_GROWTH));
        $this->assertFalse($service->canUse($tenant, GreplioCapability::AUTONOMY));
        $this->assertSame(3, $service->resolve($tenant)['max_locations']);
        $this->assertFalse($service->resolve($tenant)['over_capacity_locations']);
    }

    public function test_unlimited_is_null_not_magic_number(): void
    {
        $tenant = $this->createTenant();
        $admin = $this->adminFor($tenant);
        $plan = $this->bundle('t-unlim-'.$this->uniq(), 0, [], true);
        $this->subscribe($tenant, $admin, $plan);

        $entitlement = app(GreplioEntitlementService::class)->resolve($tenant);
        $this->assertNull($entitlement['max_locations']);
        $this->assertFalse($entitlement['over_capacity_locations']);
        $summary = app(LocationEntitlementService::class)->summary($tenant);
        $this->assertTrue($summary['is_unlimited_or_enterprise']);
    }

    public function test_deployment_gate_and_customer_policy_and_domain_still_authoritative(): void
    {
        $tenant = $this->createTenant();
        $admin = $this->adminFor($tenant);
        $plan = $this->premiumBundle();
        $this->subscribe($tenant, $admin, $plan);
        config()->set('services.greplio.autonomy.enabled', false);

        $resolution = app(GreplioEntitlementService::class)->resolution($tenant, GreplioCapability::AUTONOMY);
        $this->assertFalse($resolution['final_access']);
        $this->assertFalse($resolution['deployment_available']);
        $this->assertSame('deployment_gate_disabled', $resolution['reason']);

        $policyBlocked = app(GreplioEntitlementService::class)->resolution($tenant, GreplioCapability::AUTONOMY, [
            'customer_enabled' => false,
            'domain_ready' => true,
        ]);
        $this->assertFalse($policyBlocked['customer_enabled']);
        $this->assertFalse($policyBlocked['final_access']);
    }

    public function test_active_subscription_and_trial_states(): void
    {
        $tenant = $this->createTenant();
        $admin = $this->adminFor($tenant);
        $plan = $this->premiumBundle();
        $this->subscribe($tenant, $admin, $plan, ['trial_ends_at' => now()->addDays(5)]);

        $readiness = app(GreplioCommercialReadinessService::class)->readiness($tenant);
        $this->assertTrue($readiness['subscription_valid']);
        $this->assertSame('on_trial', $readiness['trial_state']);
        $this->assertSame('active', $readiness['subscription_status']);
    }

    public function test_grace_cancel_and_expired_semantics(): void
    {
        $tenant = $this->createTenant();
        $admin = $this->adminFor($tenant);
        $plan = $this->premiumBundle();
        $subscription = $this->subscribe($tenant, $admin, $plan, [
            'is_canceled_at_end_of_cycle' => true,
            'ends_at' => now()->addDays(10),
        ]);

        $grace = app(GreplioCommercialReadinessService::class)->readiness($tenant);
        $this->assertTrue($grace['subscription_valid']);
        $this->assertSame('renewal_cancelled', $grace['billing_action_required']);

        $subscription->update(['status' => 'canceled', 'ends_at' => now()->subDay()]);
        $expired = app(GreplioCommercialReadinessService::class)->readiness($tenant);
        $this->assertFalse($expired['subscription_valid']);
    }

    public function test_webhook_sync_is_idempotent_and_persisted_state_is_authority(): void
    {
        $tenant = $this->createTenant();
        $admin = $this->adminFor($tenant);
        $plan = $this->premiumBundle();
        $subscription = $this->subscribe($tenant, $admin, $plan);

        $audit = app(GreplioCommercialAuditService::class);
        $audit->syncSubscription($subscription);
        $audit->syncSubscription($subscription);

        $this->assertSame(1, DB::table('greplio_trust_records')
            ->where('tenant_id', $tenant->id)
            ->where('event_type', GreplioTrustEventType::PLAN_ENTITLEMENTS_CHANGED)
            ->count());

        // No checkout-return dependency: entitlement state follows the row.
        $subscription->update(['plan_id' => $this->bundle('t-switch-'.$this->uniq(), 10)->id]);
        $this->assertSame('t-switch-'.self::$seq, app(GreplioEntitlementService::class)->resolve($tenant)['plan_key']);
    }

    public function test_location_capacity_blocks_at_limit_and_preserves_existing(): void
    {
        $tenant = $this->createTenant();
        $admin = $this->adminFor($tenant);
        $plan = $this->bundle('t-loc-'.$this->uniq(), 2);
        $this->subscribe($tenant, $admin, $plan);
        $this->location($tenant, 'A');
        $this->location($tenant, 'B');

        $summary = app(LocationEntitlementService::class)->summary($tenant);
        $this->assertFalse($summary['can_add_location']);
        $this->assertSame(0, $summary['remaining_locations']);
        $this->assertSame(2, app(GreplioEntitlementService::class)->resolve($tenant)['location_summary']['current_location_count']);
    }

    public function test_bulk_import_preview_shows_exact_capacity_outcome(): void
    {
        $tenant = $this->createTenant();
        $admin = $this->adminFor($tenant);
        $plan = $this->bundle('t-import-'.$this->uniq(), 2);
        $this->subscribe($tenant, $admin, $plan);
        $this->location($tenant, 'Existing');

        $csv = "name,address,google_place_id,phone,website,timezone,language,external_location_key,manager_email,operations_owner_email\n"
            ."One,Addr 1,,,,UTC,,k1,,\n"
            ."Two,Addr 2,,,,UTC,,k2,,\n"
            ."Three,Addr 3,,,,UTC,,k3,,\n";

        $preview = app(GreplioBulkLocationImportService::class)->preview($tenant, $csv, $admin);

        $this->assertSame(1, $preview['valid']);
        $this->assertSame(2, $preview['plan_capacity_exceeded']);
        $this->assertSame(2, $preview['capacity']['max']);
        $this->assertSame(1, $preview['capacity']['current']);

        $result = app(GreplioBulkLocationImportService::class)->import($tenant, $csv, $admin);
        $this->assertSame(1, $result['locations_created']);
        $this->assertSame(2, Location::query()->where('tenant_id', $tenant->id)->count());
    }

    public function test_downgrade_over_capacity_is_non_destructive(): void
    {
        $tenant = $this->createTenant();
        $admin = $this->adminFor($tenant);
        $plan = $this->bundle('t-down-'.$this->uniq(), 10);
        $this->subscribe($tenant, $admin, $plan);
        foreach (range(1, 6) as $i) {
            $this->location($tenant, 'Venue '.$i);
        }
        $this->issueWithResolvedTask($tenant, $this->location($tenant, 'IssueLoc'));

        // Downgrade: capacity drops to 3 while 7 locations exist.
        config()->set('greplio-entitlements.bundles.'.$plan->product->slug, [
            'capabilities' => [],
            'limits' => ['max_locations' => 3],
        ]);
        $product = $plan->product;
        $product->update(['metadata' => ['max_locations' => '3']]);

        $entitlement = app(GreplioEntitlementService::class)->resolve($tenant);
        $this->assertTrue($entitlement['over_capacity_locations']);
        $this->assertSame(7, Location::query()->where('tenant_id', $tenant->id)->count());
        $this->assertSame(1, BusinessIssue::query()->where('tenant_id', $tenant->id)->count());
        $this->assertFalse(app(LocationEntitlementService::class)->summary($tenant)['can_add_location']);
    }

    public function test_agency_client_capacity_link_and_downgrade(): void
    {
        $owner = User::factory()->create();
        $agency = AgencyAccount::factory()->create(['owner_user_id' => $owner->id, 'metadata' => ['client_capacity' => 2]]);
        AgencyUserAssignment::factory()->create(['agency_id' => $agency->id, 'user_id' => $owner->id, 'role' => AgencyRole::AGENCY_OWNER]);
        $relationships = app(AgencyRelationshipService::class);
        $clientA = $this->createTenant();
        $clientB = $this->createTenant();
        $this->adminFor($clientA);
        $this->adminFor($clientB);

        $relationships->linkClient($agency, $clientA, $owner);
        $relationships->linkClient($agency, $clientB, $owner);
        $this->assertSame(2, AgencyTenant::query()->where('agency_id', $agency->id)->where('status', 'accepted')->count());

        $third = $this->createTenant();
        $this->adminFor($third);
        try {
            $relationships->linkClient($agency, $third, $owner);
            $this->fail('Expected capacity exception.');
        } catch (\InvalidArgumentException $exception) {
            $this->assertStringContainsString('capacity', $exception->getMessage());
        }

        // Downgrade: capacity 1 while 2 clients remain — no silent unlink.
        $agency->update(['metadata' => ['client_capacity' => 1]]);
        $entitlements = app(GreplioEntitlementService::class)->agencyEntitlements($agency);
        $this->assertTrue($entitlements['over_capacity_clients']);
        $this->assertSame(2, $entitlements['clients_used']);
        $this->assertSame(2, AgencyTenant::query()->where('agency_id', $agency->id)->where('status', 'accepted')->count());
        $this->assertFalse(app(GreplioEntitlementService::class)->canAddAgencyClient($agency));
    }

    public function test_self_service_agency_creation_reuses_same_user(): void
    {
        $user = User::factory()->create();
        $service = app(AgencyProvisioningService::class);
        $agency = $service->createForUser($user, 'North Agency', $user->email);

        $this->assertSame($user->id, $agency->owner_user_id);
        $this->assertSame($user->id, app(AgencyAccessService::class)->agencyForUser($user)->owner_user_id);
        $this->assertSame(1, AgencyUserAssignment::query()->where('agency_id', $agency->id)->where('user_id', $user->id)->where('role', AgencyRole::AGENCY_OWNER)->count());
        $this->assertSame(1, DB::table('agency_audit_events')->where('agency_id', $agency->id)->where('event_type', 'agency_created')->count());

        try {
            $service->createForUser($user, 'Second Agency');
            $this->fail('Expected one-agency exception.');
        } catch (\InvalidArgumentException $exception) {
            $this->assertStringContainsString('agency', strtolower($exception->getMessage()));
        }
    }

    public function test_autonomy_entitlement_gate_blocks_execution_after_downgrade(): void
    {
        config()->set('services.greplio.autonomy.enabled', true);
        $tenant = $this->createTenant();
        $admin = $this->adminFor($tenant);
        $plan = $this->premiumBundle();
        $this->subscribe($tenant, $admin, $plan);
        $location = $this->location($tenant);

        $policyService = app(GreplioAutonomyPolicyService::class);
        GreplioAutonomyPolicy::factory()->create([
            'tenant_id' => $tenant->id,
            'action_type' => GreplioActionType::REVIEW_GROWTH_CAMPAIGN_SEND,
            'mode' => GreplioAutonomyMode::AUTO_EXECUTE_WITH_LIMITS,
            'enabled' => true,
        ]);

        // Plan loses autonomy.
        config()->set('greplio-entitlements.bundles.'.$plan->product->slug, [
            'capabilities' => array_values(array_diff(config('greplio-entitlements.bundles.'.$plan->product->slug)['capabilities'], [GreplioCapability::AUTONOMY])),
            'limits' => ['max_locations' => 30],
        ]);
        $blocked = $policyService->decide($tenant, $location, GreplioActionType::REVIEW_GROWTH_CAMPAIGN_SEND, ['planned_count' => 1], now());
        $this->assertSame(GreplioExecutionDecision::BLOCKED, $blocked['execution_decision']);
        $this->assertSame('plan_not_entitled', $blocked['limit_state']);
        $this->assertFalse($blocked['can_execute_now']);
        // Policy remains stored (no destructive rollback).
        $this->assertSame(1, GreplioAutonomyPolicy::query()->where('tenant_id', $tenant->id)->count());
    }

    public function test_local_visibility_entitlement_and_effective_term_cap(): void
    {
        $tenant = $this->createTenant();
        $admin = $this->adminFor($tenant);
        $plan = $this->bundle('t-vis-'.$this->uniq(), 20, [GreplioCapability::LOCAL_VISIBILITY]);
        $this->subscribe($tenant, $admin, $plan);

        $service = app(GreplioEntitlementService::class);
        $this->assertSame(5, $service->effectiveVisibilityTermCap($tenant, 20));
        $this->assertSame(3, $service->effectiveVisibilityTermCap($tenant, 3));
        $this->assertTrue($service->canUse($tenant, GreplioCapability::LOCAL_VISIBILITY));

        $lockedTenant = $this->createTenant();
        $lockedAdmin = $this->adminFor($lockedTenant);
        $lockedPlan = $this->bundle('t-vis2-'.$this->uniq(), 5);
        $this->subscribe($lockedTenant, $lockedAdmin, $lockedPlan);
        $this->assertFalse($service->canUse($lockedTenant, GreplioCapability::LOCAL_VISIBILITY));
        $resolution = $service->resolution($lockedTenant, GreplioCapability::LOCAL_VISIBILITY);
        $this->assertSame('plan_not_entitled', $resolution['reason']);
    }

    public function test_feature_matrix_white_label_monthly_and_locked_list(): void
    {
        $tenant = $this->createTenant();
        $admin = $this->adminFor($tenant);
        $plan = $this->bundle('t-matrix-'.$this->uniq(), 15, [
            GreplioCapability::REVIEW_GROWTH,
            GreplioCapability::OUTCOME_INTELLIGENCE,
        ]);
        $this->subscribe($tenant, $admin, $plan);

        $entitlement = app(GreplioEntitlementService::class)->resolve($tenant);
        $this->assertContains(GreplioCapability::MONTHLY_REPORTS, $entitlement['capabilities']);
        $this->assertNotContains(GreplioCapability::WHITE_LABEL_REPORTS, $entitlement['capabilities']);
        $this->assertNotContains(GreplioCapability::COMPETITIVE_GROWTH, $entitlement['capabilities']);
        $this->assertNotContains(GreplioCapability::MULTI_SOURCE_REPUTATION, $entitlement['capabilities']);
        $this->assertContains(GreplioCapability::OUTCOME_INTELLIGENCE, $entitlement['capabilities']);

        $agency = AgencyAccount::factory()->create(['owner_user_id' => $admin->id, 'metadata' => ['white_label' => false]]);
        $agencyEntitlements = app(GreplioEntitlementService::class)->agencyEntitlements($agency);
        $this->assertFalse($agencyEntitlements['white_label_entitled']);
        $this->assertSame(100, $agencyEntitlements['client_capacity']);
        $this->assertNull($agencyEntitlements['staff_capacity']);
    }

    public function test_portfolio_cycle_skips_non_entitled_phases_without_failure(): void
    {
        $tenant = $this->createTenant();
        $admin = $this->adminFor($tenant);
        $plan = $this->bundle('t-cycle-'.$this->uniq(), 5);
        $this->subscribe($tenant, $admin, $plan);
        $this->location($tenant);

        $cycle = app(GreplioPortfolioOperatingCycleService::class)->run($tenant, [Location::query()->where('tenant_id', $tenant->id)->first()->id], dryRun: true);

        $this->assertSame('plan_not_entitled', $cycle['phases']['decide_review_growth']['reason']);
        $this->assertTrue($cycle['phases']['decide_review_growth']['skipped']);
        $this->assertSame('plan_not_entitled', $cycle['phases']['autonomy_execute']['reason']);
        $this->assertSame('plan_not_entitled', $cycle['phases']['outcome_intelligence']['reason']);
        $this->assertSame('dry_run', $cycle['status']);
    }

    public function test_nba_filters_premium_sources_by_entitlement(): void
    {
        $tenant = $this->createTenant();
        $admin = $this->adminFor($tenant);
        $plan = $this->bundle('t-nba-'.$this->uniq(), 5);
        $this->subscribe($tenant, $admin, $plan);
        $location = $this->location($tenant);
        $issue = BusinessIssue::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'issue_type' => 'wait_time',
            'issue_key' => 'theme:wait_time',
        ]);

        $nba = app(GreplioNextBestActionService::class)->determineFor($tenant, $admin);
        $sourceManagers = collect($nba['candidates_considered'] ?? [])->pluck('source_manager')->unique()->values()->all();
        $this->assertNotContains('review_growth', $sourceManagers);
        $this->assertNotContains('customer_data', $sourceManagers);
        $this->assertSame(0, (int) ($nba['winner']['source_manager'] === 'review_growth'));
        $this->assertTrue(is_array($nba['winner']) || $nba['winner'] === null);
    }

    public function test_management_template_autonomy_blocked_for_locked_tenant(): void
    {
        $tenant = $this->createTenant();
        $admin = $this->adminFor($tenant);
        $plan = $this->bundle('t-tpl-'.$this->uniq(), 5);
        $this->subscribe($tenant, $admin, $plan);
        $owner = User::factory()->create();
        $agency = AgencyAccount::factory()->create(['owner_user_id' => $owner->id]);
        AgencyUserAssignment::factory()->create(['agency_id' => $agency->id, 'user_id' => $owner->id, 'role' => AgencyRole::AGENCY_OWNER]);
        app(AgencyRelationshipService::class)->linkClient($agency, $tenant, $owner);
        $template = app(ManagementTemplateService::class)->createTemplate($agency, $owner, 'Auto posts', 'autonomy', [
            'policies' => [[
                'action_type' => GreplioActionType::GOOGLE_POST_PUBLICATION,
                'mode' => GreplioAutonomyMode::AUTO_EXECUTE_WITH_LIMITS,
                'enabled' => true,
                'limits' => ['max_per_day' => 1],
            ]],
        ]);

        $results = app(ManagementTemplateService::class)->applySnapshot(
            $template,
            $agency,
            $owner,
            [(int) $tenant->id],
            confirmExternalAutonomy: true,
        );

        $this->assertSame('autonomy_upgrade_required', $results[0]['reason'] ?? null);
        $this->assertFalse($results[0]['applied']);
    }

    public function test_white_label_report_branding_falls_back_safely(): void
    {
        $owner = User::factory()->create();
        $agency = AgencyAccount::factory()->create([
            'owner_user_id' => $owner->id,
            'logo_path' => 'agency/logo.png',
            'report_header' => 'CUSTOM HEADER',
            'metadata' => ['white_label' => false],
        ]);
        $tenant = $this->createTenant();
        $relationshipService = app(AgencyRelationshipService::class);
        $this->adminFor($tenant);
        $relationshipService->linkClient($agency, $tenant, $owner);

        $branding = (new \ReflectionMethod(GreplioAgencyReportService::class, 'brandingFor'))
            ->invoke(app(GreplioAgencyReportService::class), $agency, $tenant);

        $this->assertNull($branding['logo_path']);
        $this->assertNull($branding['report_header']);
        $this->assertTrue($branding['default_greplio_branding']);
    }

    public function test_commercial_readiness_reports_plan_and_capacity_truthfully(): void
    {
        $tenant = $this->createTenant();
        $admin = $this->adminFor($tenant);
        $plan = $this->bundle('t-ready-'.$this->uniq(), 5);
        $this->subscribe($tenant, $admin, $plan);
        $this->location($tenant);

        $readiness = app(GreplioCommercialReadinessService::class)->readiness($tenant);
        $this->assertTrue($readiness['subscription_valid']);
        $this->assertTrue($readiness['plan_resolved']);
        $this->assertFalse($readiness['over_capacity']);
        $this->assertSame(1, $readiness['locations_used']);
        $this->assertSame(5, $readiness['location_capacity']);
        $this->assertSame('included', app(GreplioCommercialReadinessService::class)->capabilityState($tenant, GreplioCapability::CORE_REVIEWS));
        config()->set('services.greplio.autonomy.enabled', true);
        $this->assertSame('upgrade_required', app(GreplioCommercialReadinessService::class)->capabilityState($tenant, GreplioCapability::AUTONOMY));
    }

    public function test_tenant_isolation_across_plans(): void
    {
        $tenantA = $this->createTenant();
        $adminA = $this->adminFor($tenantA);
        $planA = $this->premiumBundle();
        $this->subscribe($tenantA, $adminA, $planA);

        $tenantB = $this->createTenant();
        $adminB = $this->adminFor($tenantB);
        $planB = $this->bundle('t-iso-'.$this->uniq(), 5);
        $this->subscribe($tenantB, $adminB, $planB);

        $this->assertTrue(app(GreplioEntitlementService::class)->canUse($tenantA, GreplioCapability::AUTONOMY));
        $this->assertFalse(app(GreplioEntitlementService::class)->canUse($tenantB, GreplioCapability::AUTONOMY));
        $this->assertNotSame($planA->product->slug, $planB->product->slug);
    }

    public function test_100_tenant_entitlement_resolution_is_bounded(): void
    {
        $tenants = [];
        $plans = [];
        for ($i = 0; $i < 100; $i++) {
            $tenant = $this->createTenant();
            $admin = $this->adminFor($tenant);
            $plan = $this->bundle('t-scale-'.$i, 10, $i % 2 === 0 ? [GreplioCapability::REVIEW_GROWTH] : []);
            $this->subscribe($tenant, $admin, $plan);
            $tenants[] = $tenant;
            $plans[] = $plan;
        }

        $queryCount = 0;
        DB::listen(function ($query) use (&$queryCount): void {
            $queryCount++;
        });
        $service = app(GreplioEntitlementService::class);
        foreach ($tenants as $index => $tenant) {
            $service->canUse($tenant, GreplioCapability::REVIEW_GROWTH);
        }
        $used = $queryCount;

        $this->assertLessThan(1200, $used, 'Entitlement resolution stayed bounded (no full history scans).');
        Mail::assertNothingSent();
    }

    private function issueWithResolvedTask(Tenant $tenant, Location $location): void
    {
        $issue = BusinessIssue::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'issue_type' => 'wait_time',
            'issue_key' => 'theme:wait_time',
            'status' => 'resolved',
            'resolved_at' => now()->subDays(20),
            'first_observed_at' => now()->subDays(60),
            'last_observed_at' => now()->subDays(20),
        ]);
    }
}
