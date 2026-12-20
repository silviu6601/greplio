<?php

namespace Tests\Feature;

use App\Models\Location;
use Illuminate\Support\Str;

class R2SimulatedCommandsGuardTest extends FeatureTest
{
    public function test_reset_command_refuses_production_deployment(): void
    {
        $this->app->detectEnvironment(fn (): string => 'production');
        config()->set('profile_audit.development_tier', 'production');

        $location = Location::factory()->create([
            'name' => 'Simulated Plumbing (simulated connection)',
            'bundle_team_id' => 'simulated-team-guard',
        ]);

        $this->artisan('r2:reset-simulated', ['--location' => $location->getKey()])
            ->expectsOutputToContain('Refusing to reset a location outside a development deployment.')
            ->assertExitCode(1);
    }

    public function test_reset_command_refuses_non_simulated_customer_record(): void
    {
        $this->app->detectEnvironment(fn (): string => 'production');
        config()->set('profile_audit.development_tier', 'development');

        $location = Location::factory()->create([
            'name' => 'Genuine Plumbing',
            'bundle_team_id' => 'team-real-'.Str::uuid(),
        ]);

        $this->artisan('r2:reset-simulated', ['--location' => $location->getKey()])
            ->expectsOutputToContain('Refusing to reset a location that is not an isolated QA simulation')
            ->assertExitCode(1);
    }

    public function test_provider_change_command_refuses_non_simulated_customer_record(): void
    {
        $this->app->detectEnvironment(fn (): string => 'production');
        config()->set('profile_audit.development_tier', 'development');

        $location = Location::factory()->create([
            'name' => 'Genuine Plumbing',
            'bundle_team_id' => 'team-real-'.Str::uuid(),
        ]);

        $this->artisan('r2:simulate-provider-change', [
            '--location' => $location->getKey(),
            '--services' => 'Drain Cleaning,AC Repair',
        ])
            ->expectsOutputToContain('Refusing to change a location that is not an isolated QA simulation')
            ->assertExitCode(1);
    }
}
