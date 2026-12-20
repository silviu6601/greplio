<?php

namespace Tests\Feature;

use App\Models\Location;
use App\Models\ProfileSnapshot;
use App\Models\User;
use App\Services\ReviewManager\ReviewGrowthService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class ReviewGrowthServiceTest extends FeatureTest
{
    public function test_generates_qr_material_with_official_review_destination(): void
    {
        Storage::fake('public');
        [$location, $manager] = $this->locationWithPlaceId();

        $material = app(ReviewGrowthService::class)->generateMaterial($location, $manager, 'business_card');

        $this->assertSame('business_card', $material->material_type);
        $this->assertStringStartsWith('https://search.google.com/local/writereview?placeid=', $material->review_url);
        $this->assertStringEndsWith('/r/'.$material->uuid, $material->scan_url);
        Storage::disk('public')->assertExists($material->qr_path);
        Storage::disk('public')->assertExists($material->pdf_path);
        Storage::disk('public')->assertExists($material->png_path);
        $this->assertStringStartsWith('%PDF', Storage::disk('public')->get($material->pdf_path));
        $this->assertStringStartsWith("\x89PNG", Storage::disk('public')->get($material->png_path));
        $this->assertNotSame($material->qr_path, $material->png_path);
        $this->assertNotSame(
            Storage::disk('public')->get($material->qr_path),
            Storage::disk('public')->get($material->png_path),
        );
    }

    public function test_rejects_material_without_verified_review_destination(): void
    {
        Storage::fake('public');
        $tenant = $this->createTenant();
        $manager = $this->createUser($tenant);
        $location = Location::factory()->create([
            'tenant_id' => $tenant->getKey(),
            'name' => 'No place id yet',
            'google_connection_status' => 'connected',
        ]);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('verified Google review destination');

        app(ReviewGrowthService::class)->generateMaterial($location, $manager, 'poster');
    }

    public function test_scan_recording_deduplicates_automated_repeat_scans(): void
    {
        Storage::fake('public');
        [$location, $manager] = $this->locationWithPlaceId();
        $material = app(ReviewGrowthService::class)->generateMaterial($location, $manager, 'table_tent');
        $request = Request::create($material->scan_url, 'GET', [], [], [], ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_USER_AGENT' => 'qa-bot']);

        app(ReviewGrowthService::class)->recordScan($material, $request);
        app(ReviewGrowthService::class)->recordScan($material, $request);

        $this->assertSame(1, $material->scans()->count());
    }

    public function test_reminder_snooze_and_completion_persist(): void
    {
        [$location, $manager] = $this->locationWithPlaceId();
        $reminder = app(ReviewGrowthService::class)->createReminder($location, $manager, null, 'Ask at checkout');

        app(ReviewGrowthService::class)->snoozeReminder($reminder);
        $this->assertSame('snoozed', $reminder->refresh()->status);
        $this->assertNotNull($reminder->snooze_until);

        app(ReviewGrowthService::class)->completeReminder($reminder);
        $this->assertSame('completed', $reminder->refresh()->status);
        $this->assertNotNull($reminder->completed_at);
    }

    public function test_long_business_names_render_inside_print_dimensions(): void
    {
        Storage::fake('public');
        $tenant = $this->createTenant();
        $manager = $this->createUser($tenant);
        $location = Location::factory()->create([
            'tenant_id' => $tenant->getKey(),
            'name' => 'Radiant Plumbing Air Conditioning Electrical Heating Cooling And Drain Experts LLC',
            'google_connection_status' => 'connected',
            'google_connected_at' => now(),
        ]);
        ProfileSnapshot::factory()->create([
            'tenant_id' => $tenant->getKey(),
            'location_id' => $location->getKey(),
            'provider' => 'bundle_social',
            'status' => 'completed',
            'normalized' => ['business_name' => $location->name, 'place_id' => 'ChIJ-test-long-name'],
        ]);

        foreach (['poster', 'table_tent'] as $type) {
            $material = app(ReviewGrowthService::class)->generateMaterial($location, $manager, $type);
            $image = @getimagesizefromstring(Storage::disk('public')->get($material->png_path));
            $this->assertNotFalse($image, "{$type} PNG should be a valid image");
            $this->assertGreaterThan(1000, $image[0]);
            $this->assertGreaterThan(1000, $image[1]);
        }
    }

    /**
     * @return array{0: Location, 1: User}
     */
    private function locationWithPlaceId(): array
    {
        $tenant = $this->createTenant();
        $manager = $this->createUser($tenant);
        $location = Location::factory()->create([
            'tenant_id' => $tenant->getKey(),
            'name' => 'Radiant Plumbing',
            'google_connection_status' => 'connected',
            'google_connected_at' => now(),
        ]);
        ProfileSnapshot::factory()->create([
            'tenant_id' => $tenant->getKey(),
            'location_id' => $location->getKey(),
            'provider' => 'bundle_social',
            'status' => 'completed',
            'normalized' => ['business_name' => 'Radiant Plumbing', 'place_id' => 'ChIJ-test-place-id'],
        ]);

        return [$location, $manager];
    }
}
