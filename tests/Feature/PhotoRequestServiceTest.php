<?php

namespace Tests\Feature;

use App\Models\Location;
use App\Models\User;
use App\Services\ContentManager\PhotoRequestService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

class PhotoRequestServiceTest extends FeatureTest
{
    public function test_owner_can_request_upload_approve_and_preview_photo(): void
    {
        Storage::fake('local');
        [$location, $manager, $service] = $this->context();

        $request = $service->createRequest($location, $manager, 'A photo of your completed installation.', null);
        $file = UploadedFile::fake()->image('install.jpg', 800, 600);

        $service->upload($request, $file, true, 'owner');

        $this->assertSame('uploaded', $request->refresh()->status);
        $this->assertNotNull($request->storage_path);
        $this->assertNotNull($request->consent_confirmed_at);
        Storage::disk('local')->assertExists($request->storage_path);

        $service->approve($location, $manager, $request->getKey());

        $this->assertSame('approved', $request->refresh()->status);
        $this->assertSame($request->storage_path, $service->previewPath($location, $request->getKey()));
    }

    public function test_expired_link_cannot_be_uploaded(): void
    {
        Storage::fake('local');
        [$location, $manager, $service] = $this->context();
        $request = $service->createRequest($location, $manager, 'Storefront photo', null);
        $request->forceFill(['expires_at' => now()->subMinute()])->save();

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('expired');

        $service->assertUploadable($request);
    }

    public function test_single_use_link_cannot_be_replayed(): void
    {
        Storage::fake('local');
        [$location, $manager, $service] = $this->context();
        $request = $service->createRequest($location, $manager, 'Team photo', null);
        $file = UploadedFile::fake()->image('team.jpg', 500, 500);

        $service->upload($request, $file, true);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('already been used');

        $service->assertUploadable($request->refresh());
    }

    public function test_unsupported_file_type_is_rejected(): void
    {
        Storage::fake('local');
        [$location, $manager, $service] = $this->context();
        $request = $service->createRequest($location, $manager, 'Storefront photo', null);
        $file = UploadedFile::fake()->create('notes.txt', 100, 'text/plain');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Only JPEG, PNG or WebP');

        $service->upload($request, $file, true);
    }

    public function test_cross_location_access_is_denied(): void
    {
        Storage::fake('local');
        [$location, $manager, $service] = $this->context();
        $other = Location::factory()->create([
            'tenant_id' => $location->tenant_id,
            'name' => 'Other location',
            'google_connection_status' => 'connected',
        ]);
        $request = $service->createRequest($location, $manager, 'Team photo', null);
        $file = UploadedFile::fake()->image('team.jpg', 500, 500);
        $service->upload($request, $file, true);

        $this->expectException(ModelNotFoundException::class);

        $service->approve($other, $manager, $request->getKey());
    }

    /**
     * @return array{0: Location, 1: User, 2: PhotoRequestService}
     */
    private function context(): array
    {
        $tenant = $this->createTenant();
        $manager = $this->createUser($tenant);
        $this->giveTenantRole($tenant, $manager, 'admin');
        $location = Location::factory()->create([
            'tenant_id' => $tenant->getKey(),
            'name' => 'Radiant Plumbing',
            'google_connection_status' => 'connected',
            'google_connected_at' => now(),
        ]);

        return [$location, $manager, app(PhotoRequestService::class)];
    }
}
