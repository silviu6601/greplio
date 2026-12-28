<?php

namespace Tests\Feature;

use App\Filament\Dashboard\Pages\WeeklySummary;
use App\Models\Location;
use App\Services\LocationAccessService;
use App\Services\WeeklyManager\WeeklyManagerService;
use Filament\Facades\Filament;
use Illuminate\Support\Str;
use Livewire\Livewire;

class WeeklySummaryPageTest extends FeatureTest
{
    public function test_authorized_customer_sees_weekly_summary_empty_state(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        $this->giveTenantRole($tenant, $user, 'admin');
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Harbor & Bean',
            'bundle_team_id' => 'team-'.Str::uuid(),
            'google_account_id' => 'account-1',
            'google_location_id' => 'accounts/1/locations/2',
            'google_connection_status' => 'connected',
            'google_connected_at' => now(),
        ]);
        app(LocationAccessService::class)->assign($user, $location);

        Livewire::test(WeeklySummary::class, ['location' => $location->id])
            ->assertSee('Weekly summary')
            ->assertSee('No weekly summary yet.');
    }

    public function test_repeated_runs_in_one_week_are_shown_as_one_summary(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        $this->giveTenantRole($tenant, $user, 'admin');
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        app(LocationAccessService::class)->assign($user, $location);
        $weekly = app(WeeklyManagerService::class);
        $weekly->run($location, 'manual');
        $weekly->run($location, 'manual');

        $cycles = Livewire::test(WeeklySummary::class, ['location' => $location->id])->instance()->cycles();

        $this->assertCount(1, $cycles);
        $this->assertSame($cycles->pluck('period_key')->unique()->count(), $cycles->count());
    }
}
