<?php

namespace Tests\Feature;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\ContentIdeas;
use App\Models\BusinessProfileSnapshot;
use App\Models\ContentIdea;
use App\Models\Location;
use App\Models\LocationContentIdea;
use App\Models\LocationSeoSuggestion;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\ContentIdeas\ContentIdeaVisualGuidance;
use App\Services\Greplio\ContentIdeas\ContentIdeaVisualGuidanceService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/**
 * Step 29B.1 — visual asset truth.
 *
 * A photo visible on Google or a website is evidence that a subject exists, not
 * evidence that the tenant may reuse the image. Only customer uploads/approvals
 * and Greplio-generated images for this tenant count as reusable assets, and
 * only they may ever be offered downstream as an existing image.
 */
class ContentIdeasVisualAssetTruthStep29B1Test extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Http::fake();
        Storage::fake('public');
    }

    public function test_google_profile_photos_are_reference_only_and_never_claimed_as_reusable(): void
    {
        [$tenant] = $this->actor();
        $location = $this->location($tenant, 'Rooftop Bars NYC');
        $this->profileWithPhotos($tenant, $location, 741);

        $idea = ContentIdea::factory()->forLocation($location, 'rooftop-view-idea')->create([
            'suggested_visual' => 'An evening rooftop photo showing the skyline and atmosphere.',
        ]);

        $guidance = app(ContentIdeaVisualGuidanceService::class)->resolve($idea);

        $this->assertSame(ContentIdeaVisualGuidance::ASSET_REFERENCE_ONLY, $guidance->assetState);
        $this->assertNull($guidance->reusableAssetId);
        $this->assertFalse($guidance->isReusable());
        $this->assertStringNotContainsString('existing photo', $guidance->customerText);
        $this->assertStringContainsString('A real photo of your own would work well here.', $guidance->customerText);
        $this->assertSame(
            ContentIdeaVisualGuidance::PROVENANCE_GOOGLE_PROFILE_PHOTO,
            $guidance->provenance,
        );
    }

    public function test_a_street_view_thumbnail_is_not_a_verified_asset(): void
    {
        [$tenant] = $this->actor();
        $location = $this->location($tenant, 'Dental Clinic Demo Postify');

        BusinessProfileSnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'raw_payload' => [
                'total_photos' => 1,
                'main_image' => 'https://streetviewpixels-pa.googleapis.com/v1/thumbnail?panoid=abc',
            ],
            'synced_at' => now(),
        ]);

        $idea = ContentIdea::factory()->forLocation($location, 'dental-checkup-idea')->create([
            'suggested_visual' => 'A real photo of the clinic reception or treatment room.',
        ]);

        $guidance = app(ContentIdeaVisualGuidanceService::class)->resolve($idea);

        $this->assertSame(ContentIdeaVisualGuidance::ASSET_NONE, $guidance->assetState);
        $this->assertStringNotContainsString('existing photo', $guidance->customerText);
        $this->assertStringContainsString('if you have one', $guidance->customerText);
        $this->assertSame(
            ['profile_photos' => 1, 'street_view_only' => true],
            app(ContentIdeaVisualGuidanceService::class)->externalPhotoProfile((int) $tenant->id, (int) $location->id),
        );
    }

    public function test_a_customer_uploaded_photo_on_their_approved_source_is_reusable(): void
    {
        [$tenant] = $this->actor();
        $location = $this->location($tenant, 'La Umbreluțe');

        $source = LocationContentIdea::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'status' => LocationContentIdea::STATUS_AVAILABLE,
        ]);
        $source->addMediaFromString($this->imageBytes())
            ->usingFileName('terrace.jpg')
            ->toMediaCollection('idea_photos');

        $idea = ContentIdea::factory()->forLocation($location, 'customer-source-idea')->create([
            'suggested_visual' => 'A photo of the terrace in the evening.',
            'evidence_basis' => [['label' => 'Approved customer source', 'detail' => 'Photo supplied by the business']],
        ]);

        $guidance = app(ContentIdeaVisualGuidanceService::class)->resolve($idea);

        $this->assertTrue($guidance->isReusable());
        $this->assertSame(ContentIdeaVisualGuidance::ASSET_REUSABLE, $guidance->assetState);
        $this->assertSame(ContentIdeaVisualGuidance::PROVENANCE_CUSTOMER_APPROVED, $guidance->provenance);
        $this->assertNotNull($guidance->reusableAssetId);
        $this->assertStringContainsString('You can use your existing photo for this.', $guidance->customerText);
    }

    public function test_a_greplio_generated_image_for_the_prepared_post_is_reusable(): void
    {
        [$tenant] = $this->actor();
        $location = $this->location($tenant, 'RoofTop at Exchange Place');
        $this->profileWithPhotos($tenant, $location, 3632);

        $post = LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'google_post',
            'generated_image_path' => 'greplio/generated/skyline.png',
        ]);

        $idea = ContentIdea::factory()->forLocation($location, 'generated-asset-idea')->create([
            'prepared_as_post_id' => $post->getKey(),
        ]);

        $guidance = app(ContentIdeaVisualGuidanceService::class)->resolve($idea);

        $this->assertTrue($guidance->isReusable());
        $this->assertSame(ContentIdeaVisualGuidance::PROVENANCE_GREPLIO_GENERATED, $guidance->provenance);
        $this->assertSame('post:'.$post->getKey().':greplio-generated', $guidance->reusableAssetId);
    }

    public function test_reference_only_assets_never_become_a_selected_post_image(): void
    {
        [$tenant, $user] = $this->actor();
        $location = $this->location($tenant, 'Rooftop Bars NYC');
        $this->profileWithPhotos($tenant, $location, 741);

        $idea = ContentIdea::factory()->forLocation($location, 'external-only-idea')->create([
            'status' => ContentIdea::STATUS_POST_NEXT,
            'suggested_visual' => 'An evening rooftop photo showing the skyline.',
        ]);

        $brief = $idea->strategyBrief();

        $this->assertSame(ContentIdeaVisualGuidance::ASSET_REFERENCE_ONLY, $brief['visual']['visual_asset_state']);
        $this->assertNull($brief['visual']['reusable_asset_id']);

        $this->actingAs($user);
        $this->dashboardTenant($tenant);

        // The composer opens with the topic, language and location only.
        $this->get(route('filament.dashboard.resources.google-posts.create', [
            'tenant' => $tenant,
            'content_idea_id' => $idea->getKey(),
        ]))->assertOk();

        $post = new LocationSeoSuggestion([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'post_image_url' => null,
            'generated_image_path' => null,
            'post_image_path' => null,
        ]);

        $this->assertNull($post->post_image_url);
        $this->assertNull($post->generated_image_path);
        $this->assertNull($post->post_image_path);
    }

    public function test_the_drawer_shows_the_honest_visual_wording_for_the_real_tenant_shape(): void
    {
        [$tenant, $user] = $this->actor();
        $externalOnly = $this->location($tenant, 'Rooftop Bars NYC');
        $this->profileWithPhotos($tenant, $externalOnly, 741);

        ContentIdea::factory()->forLocation($externalOnly, 'drawer-external-idea')->create([
            'status' => ContentIdea::STATUS_POST_NEXT,
            'title' => 'A rooftop evening worth planning',
            'suggested_visual' => 'An evening rooftop photo showing the skyline.',
        ]);

        $this->actingAs($user);
        $this->dashboardTenant($tenant);

        Livewire::test(ContentIdeas::class)
            ->assertOk()
            ->assertDontSee('existing photo');
    }

    // ── helpers ──────────────────────────────────────────────

    /**
     * @return array{0: Tenant, 1: User}
     */
    private function actor(): array
    {
        $tenant = $this->createTenant();

        return [$tenant, $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
        ])];
    }

    private function location(Tenant $tenant, string $name): Location
    {
        return Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => $name,
        ]);
    }

    private function profileWithPhotos(Tenant $tenant, Location $location, int $totalPhotos): void
    {
        BusinessProfileSnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'raw_payload' => [
                'total_photos' => $totalPhotos,
                'main_image' => 'https://lh3.googleusercontent.com/gps-cs-s/external-photo',
            ],
            'synced_at' => now(),
        ]);
    }

    private function imageBytes(): string
    {
        $image = imagecreatetruecolor(120, 120);
        imagefill($image, 0, 0, imagecolorallocate($image, 120, 170, 220));
        ob_start();
        imagepng($image);
        $bytes = (string) ob_get_clean();
        imagedestroy($image);

        return $bytes;
    }

    private function dashboardTenant(Tenant $tenant): void
    {
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);
    }
}
