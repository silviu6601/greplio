<?php

namespace Tests\Feature;

use App\Models\BusinessAction;
use App\Models\BusinessFact;
use App\Models\Location;
use App\Services\BusinessManager\BusinessContextService;
use App\Services\LocationAccessService;
use App\Services\ProfileOptimization\ProfileAuthorizationService;

class MultiLocationIsolationTest extends FeatureTest
{
    public function test_location_manager_cannot_approve_another_location_change(): void
    {
        $tenant = $this->createTenant();
        $managerA = $this->createUser($tenant);
        $locationA = $this->location($tenant, 'Location A');
        $locationB = $this->location($tenant, 'Location B');
        app(LocationAccessService::class)->assign($managerA, $locationA);

        $action = BusinessAction::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $locationB->id,
            'registry_key' => 'update_profile_description',
            'field_key' => 'business_description',
            'status' => 'awaiting_approval',
            'allowed_operation' => 'profile_update',
            'current_value' => ['text' => 'Old'],
            'proposed_value' => ['text' => 'New description'],
            'current_value_hash' => hash('sha256', json_encode('Old')),
            'approval_requirement' => 'specific_customer_authorization',
            'risk_level' => 'medium',
            'required_facts' => ['business_description', 'primary_category'],
        ]);

        app(ProfileAuthorizationService::class)->authorizeAction($action, $managerA, 'approve');

        $this->assertSame('needs_confirmation', $action->refresh()->status);
        $this->assertSame('authorization_revoked', $action->failure_code);
    }

    public function test_facts_confirmed_at_one_location_do_not_leak_to_another(): void
    {
        $tenant = $this->createTenant();
        $locationA = $this->location($tenant, 'Location A');
        $locationB = $this->location($tenant, 'Location B');
        $context = app(BusinessContextService::class);

        $context->putFact(
            $locationA,
            'services',
            ['text' => 'Emergency plumbing'],
            'profile',
            BusinessFact::CUSTOMER_CONFIRMED,
            'customer',
            'Customer',
            now(),
            confirmedAt: now(),
            freshUntil: now()->addYear(),
        );

        $this->assertDatabaseHas('business_facts', [
            'location_id' => $locationA->id,
            'key' => 'services',
            'verification_status' => 'customer_confirmed',
        ]);
        $this->assertDatabaseMissing('business_facts', [
            'location_id' => $locationB->id,
            'key' => 'services',
        ]);
    }

    public function test_pausing_one_location_does_not_pause_unrelated_locations(): void
    {
        $tenant = $this->createTenant();
        $locationA = $this->location($tenant, 'Location A');
        $locationB = $this->location($tenant, 'Location B');
        $context = app(BusinessContextService::class);

        $context->pause($locationA);

        $this->assertTrue($context->state($locationA)->isPaused());
        $this->assertFalse($context->state($locationB)->isPaused());
    }

    private function location($tenant, string $name): Location
    {
        return Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => $name,
            'bundle_team_id' => 'team-'.uniqid(),
            'google_account_id' => 'account-'.uniqid(),
            'google_location_id' => 'accounts/1/locations/'.uniqid(),
            'google_connection_status' => 'connected',
            'google_connected_at' => now(),
        ]);
    }
}
