<?php

namespace Tests\Feature;

use App\Jobs\Greplio\GenerateLocationSeoSuggestionsJob;
use App\Models\Location;
use Illuminate\Support\Facades\Bus;

class LocationSeoSuggestionsTest extends FeatureTest
{
    public function test_suggestions_command_dispatches_location_seo_job(): void
    {
        Bus::fake();
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        $this->artisan('greplio:generate-location-seo-suggestions --tenant-id='.$tenant->id.' --provider=rule_based')
            ->expectsOutputToContain('jobs_dispatched=1')
            ->assertExitCode(0);

        Bus::assertDispatched(GenerateLocationSeoSuggestionsJob::class, fn (GenerateLocationSeoSuggestionsJob $job): bool => $job->tenantId === $tenant->id
            && $job->locationId === $location->id);
    }
}
