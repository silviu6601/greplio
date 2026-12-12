<?php

namespace Tests\Feature;

use App\Constants\LocationAccessLevel;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\ProfileOptimization;
use App\Models\BusinessAction;
use App\Models\BusinessAssessment;
use App\Models\BusinessFact;
use App\Models\BusinessGrowthPlan;
use App\Models\Location;
use App\Models\ProfileAudit;
use App\Models\ProfileGuardScan;
use App\Models\ProfileSnapshot;
use App\Services\LocationAccessService;
use App\Services\Prospects\ProfileChecklist;
use Filament\Facades\Filament;
use Illuminate\Support\Str;
use Livewire\Livewire;

class MyAiManagerDashboardTest extends FeatureTest
{
    public function test_customer_sees_the_six_first_person_manager_sections_with_prepared_content(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        $this->giveTenantRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        $location = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Harbor & Bean']);
        app(LocationAccessService::class)->assign($user, $location, LocationAccessLevel::MANAGER);

        $snapshot = ProfileSnapshot::factory()->create(['tenant_id' => $tenant->id, 'location_id' => $location->id]);
        ProfileAudit::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'authorized_snapshot_id' => $snapshot->id,
            'status' => 'completed',
            'summary' => 'Your profile is accurate and growing.',
            'section_analysis' => [
                ['section' => 'Business description', 'assessed' => 1, 'observed' => 1, 'explicit_empty' => 0, 'unknown' => 0, 'needs_confirmation' => 0],
            ],
            'limitations' => [],
        ]);

        $assessment = BusinessAssessment::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
        ]);
        $plan = BusinessGrowthPlan::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'business_assessment_id' => $assessment->id,
            'status' => 'active',
        ]);

        BusinessAction::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'business_growth_plan_id' => $plan->id,
            'registry_key' => 'update_profile_description',
            'title' => 'Improved business description',
            'purpose' => 'Explain what makes the business different.',
            'status' => 'awaiting_approval',
            'execution_status' => 'awaiting_approval',
            'proposed_value' => ['text' => 'Harbor & Bean is a friendly neighborhood coffee shop.'],
            'allowed_operation' => 'profile_update',
        ]);

        BusinessAction::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'business_growth_plan_id' => $plan->id,
            'registry_key' => 'update_primary_category',
            'title' => 'Primary category corrected',
            'purpose' => 'Match how customers search.',
            'status' => 'applied_verified',
            'execution_status' => 'applied_verified',
            'proposed_value' => ['name' => 'Coffee shop'],
            'allowed_operation' => 'profile_update',
        ]);

        BusinessFact::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'key' => 'Wheelchair accessible entrance',
            'category' => 'accessibility',
            'value' => ['text' => 'Yes'],
            'source_type' => BusinessFact::VERIFIED_PROVIDER,
            'verification_status' => 'verified',
        ]);

        ProfileGuardScan::query()->create([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'snapshot_id' => $snapshot->id,
            'status' => 'completed',
            'risk_level' => 'low',
            'summary' => 'No unwanted changes to your profile.',
            'findings' => [],
            'finished_at' => now(),
            'retention_expires_at' => now()->addDays(30),
        ]);

        Livewire::test(ProfileOptimization::class, ['location' => $location->id])
            ->assertSee('What I have discovered')
            ->assertSee('Your profile, area by area')
            ->assertSee('Approve this exact change')
            ->assertSee('What I have completed')
            ->assertSee('What I am monitoring')
            ->assertSee('Current')
            ->assertSee('Proposed')
            ->assertSee('Harbor & Bean is a friendly neighborhood coffee shop.');
    }

    public function test_connected_checklist_reports_confirmed_empty_fields(): void
    {
        $rows = collect(app(ProfileChecklist::class)->connectedRows([
            'primary_category' => ['displayName' => 'Coffee shop'],
            'description' => null,
            'primary_phone' => '+1 555 0100',
        ]))->keyBy('field');

        $this->assertSame('observed', $rows['Primary category']['state']);
        $this->assertSame('confirmed_empty', $rows['Business description']['state']);
        $this->assertSame('observed', $rows['Phone number']['state']);
        $this->assertFalse($rows->has('Photos'));
    }
}
