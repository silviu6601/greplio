<?php

namespace Tests\Feature;

use App\Filament\Dashboard\Resources\Locations\LocationResource;
use App\Filament\Dashboard\Resources\Locations\Pages\ViewLocation;
use App\Filament\Dashboard\Resources\LocationSeoEventPosts\LocationSeoEventPostResource;
use App\Models\Location;
use App\Models\Tenant;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class DashboardSmokeTest extends TestCase
{
    private Tenant $tenant;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();

        $this->tenant = Tenant::factory()->create();
        $this->user = User::factory()->create();
        $this->user->tenants()->attach($this->tenant->id);

        $this->actingAs($this->user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($this->tenant);
    }

    public function test_no_bad_fn_string_s_closures_exist(): void
    {
        $files = array_merge(
            glob(app_path('Filament/**/*.php')),
            glob(resource_path('views/filament/**/*.php')),
        );

        $bad = [];
        foreach ($files as $file) {
            $content = file_get_contents($file);
            if (preg_match('/fn\s*\(\s*string\s+\$s\b/', $content)) {
                $bad[] = str_replace(base_path().'/', '', $file);
            }
        }

        $this->assertEmpty($bad, 'Bad Filament closures (fn(string $s)) found in: '.implode(', ', $bad));
    }

    public function test_location_seo_event_posts_resource_loads(): void
    {
        $this->assertTrue(
            class_exists(LocationSeoEventPostResource::class)
        );
    }

    public function test_locations_resource_loads(): void
    {
        $this->assertTrue(
            class_exists(LocationResource::class)
        );
    }

    public function test_location_view_page_resource_loads(): void
    {
        Location::factory()->create([
            'tenant_id' => $this->tenant->id,
            'city' => 'Test City',
            'state' => 'TS',
            'country' => 'US',
        ]);

        $this->assertTrue(
            class_exists(ViewLocation::class)
        );
    }
}
