<?php

namespace Tests\Feature;

use App\Constants\TenancyPermissionConstants;
use App\Models\Location;
use App\Models\LocationUserAssignment;
use App\Models\ReputationTask;
use App\Models\Review;
use App\Models\ReviewRequestAsset;
use App\Models\ReviewRequestCampaign;
use App\Models\ReviewRequestRecipient;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Gate;

class LocationScopedPolicyTest extends FeatureTest
{
    public function test_assigned_user_can_view_assigned_records_but_not_unassigned_records(): void
    {
        $tenant = $this->createTenant();
        $locationA = Location::factory()->create(['tenant_id' => $tenant->id]);
        $locationB = Location::factory()->create(['tenant_id' => $tenant->id]);
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEW_REQUESTS,
        ]);
        LocationUserAssignment::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $locationA->id,
            'user_id' => $user->id,
        ]);

        $reviewA = Review::factory()->create(['location_id' => $locationA->id]);
        $reviewB = Review::factory()->create(['location_id' => $locationB->id]);
        $campaignA = ReviewRequestCampaign::factory()->create(['location_id' => $locationA->id]);
        $campaignB = ReviewRequestCampaign::factory()->create(['location_id' => $locationB->id]);
        $assetA = ReviewRequestAsset::factory()->create(['location_id' => $locationA->id]);
        $assetB = ReviewRequestAsset::factory()->create(['location_id' => $locationB->id]);
        $recipientA = ReviewRequestRecipient::factory()->create(['location_id' => $locationA->id]);
        $recipientB = ReviewRequestRecipient::factory()->create(['location_id' => $locationB->id]);

        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        $this->assertTrue(Gate::forUser($user)->allows('view', $locationA));
        $this->assertFalse(Gate::forUser($user)->allows('view', $locationB));
        $this->assertTrue(Gate::forUser($user)->allows('view', $reviewA));
        $this->assertFalse(Gate::forUser($user)->allows('view', $reviewB));
        $this->assertTrue(Gate::forUser($user)->allows('view', $campaignA));
        $this->assertFalse(Gate::forUser($user)->allows('view', $campaignB));
        $this->assertTrue(Gate::forUser($user)->allows('view', $assetA));
        $this->assertFalse(Gate::forUser($user)->allows('view', $assetB));
        $this->assertTrue(Gate::forUser($user)->allows('view', $recipientA));
        $this->assertFalse(Gate::forUser($user)->allows('view', $recipientB));
    }

    public function test_assigned_user_cannot_edit_unassigned_task(): void
    {
        $tenant = $this->createTenant();
        $locationA = Location::factory()->create(['tenant_id' => $tenant->id]);
        $locationB = Location::factory()->create(['tenant_id' => $tenant->id]);
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEWS,
        ]);
        LocationUserAssignment::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $locationA->id,
            'user_id' => $user->id,
        ]);
        $taskA = ReputationTask::factory()->create(['location_id' => $locationA->id]);
        $taskB = ReputationTask::factory()->create(['location_id' => $locationB->id]);

        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        $this->assertTrue(Gate::forUser($user)->allows('update', $taskA));
        $this->assertFalse(Gate::forUser($user)->allows('update', $taskB));
    }

    public function test_cross_tenant_record_is_denied_even_with_location_assignment(): void
    {
        $tenantA = $this->createTenant();
        $tenantB = $this->createTenant();
        $locationA = Location::factory()->create(['tenant_id' => $tenantA->id]);
        $locationB = Location::factory()->create(['tenant_id' => $tenantB->id]);
        $user = $this->createUser($tenantA, [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
        ]);
        LocationUserAssignment::query()->create([
            'tenant_id' => $tenantA->id,
            'location_id' => $locationA->id,
            'user_id' => $user->id,
        ]);
        $reviewB = Review::factory()->create(['location_id' => $locationB->id]);

        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenantA);

        $this->assertFalse(Gate::forUser($user)->allows('view', $reviewB));
    }
}
