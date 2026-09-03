<?php

namespace Tests\Feature;

use App\Console\Commands\Greplio\Step20CRealMultiLocationPilotCommand;
use App\Constants\TenancyPermissionConstants;
use App\Models\Location;
use App\Models\LocationSeoSuggestion;
use App\Services\TenantPermissionService;
use Illuminate\Support\Facades\Http;

/**
 * Step 20C real multi-location pilot command: ownership, deterministic
 * candidate selection, and marker idempotence. Dry-run only — no real AI or
 * provider calls are made in tests.
 */
class Step20CRealMultiLocationPilotCommandTest extends FeatureTest
{
    public function test_dry_run_lists_authorized_location_and_candidate_without_writes_or_provider_calls(): void
    {
        Http::fake();

        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Dry Run Test Bar',
            'city' => 'New York',
            'state' => 'NY',
            'country' => 'US',
        ]);
        $candidate = LocationSeoSuggestion::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'review_driven_content',
            'priority' => 'medium',
            'status' => 'suggested',
            'title' => 'Feature the atmosphere guests mention most',
            'summary' => 'Use recurring positive review themes about service, atmosphere and food quality for a grounded, photo-led post without unsupported claims.',
        ]);

        $this->artisan('greplio:step20c-real-multilocation-pilot', [
            'email' => $user->email,
            '--dry-run' => true,
        ])
            ->expectsOutputToContain('USER_FOUND: YES')
            ->expectsOutputToContain('AUTHORIZED_ACTIVE_LOCATIONS: 1')
            ->expectsOutputToContain('candidate: '.$candidate->id)
            ->assertSuccessful();

        Http::assertNothingSent();
        $this->assertSame(0, LocationSeoSuggestion::query()
            ->where('metadata->pilot->marker', Step20CRealMultiLocationPilotCommand::PILOT_MARKER)
            ->count());
    }

    public function test_dry_run_skips_location_when_pilot_draft_already_exists(): void
    {
        Http::fake();

        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'status' => 'active',
        ]);
        LocationSeoSuggestion::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'google_post',
            'priority' => 'high',
            'status' => 'suggested',
            'publish_status' => 'draft',
            'title' => 'Pilot draft',
            'summary' => 'Grounded pilot draft copy.',
            'suggested_post_text' => 'Grounded pilot draft copy.',
            'metadata' => [
                'pilot' => [
                    'marker' => Step20CRealMultiLocationPilotCommand::PILOT_MARKER,
                    'step' => Step20CRealMultiLocationPilotCommand::PILOT_STEP,
                ],
            ],
        ]);

        $this->artisan('greplio:step20c-real-multilocation-pilot', [
            'email' => $user->email,
            '--dry-run' => true,
        ])
            ->expectsOutputToContain('already_prepared')
            ->assertSuccessful();

        Http::assertNothingSent();
    }

    public function test_command_stops_when_exact_user_email_is_not_found(): void
    {
        $this->artisan('greplio:step20c-real-multilocation-pilot', [
            'email' => 'missing-step20c@example.com',
            '--dry-run' => true,
        ])
            ->expectsOutputToContain('USER_NOT_FOUND')
            ->assertExitCode(1);
    }
}
