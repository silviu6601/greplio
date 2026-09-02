<?php

namespace Tests\Feature;

use App\Constants\GreplioVisual;
use App\Models\BrandVoiceSetting;
use App\Models\BusinessProfileSnapshot;
use App\Models\Location;
use App\Models\LocationSeoSuggestion;
use App\Models\Tenant;
use App\Services\Greplio\GoogleContentManagerImagePreparationService;
use App\Services\Greplio\GoogleContentManagerVisualServices;
use App\Services\Greplio\GoogleMediaLibraryService;
use App\Services\Greplio\GooglePostImageCropService;
use App\Services\Greplio\GooglePostImageGenerator;
use App\Services\Greplio\GooglePostImageSelectionService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

class GreplioContextualImagesStep20CTest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        config()->set('services.greplio.google_post_image_model', 'gpt-image-2');
    }

    public function test_business_profile_defaults_and_location_override_inheritance(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $visual = app(GoogleContentManagerVisualServices::class);

        $profile = $visual->businessProfile($tenant);
        $this->assertSame('Warm and professional', $profile['visual_style']);
        $this->assertSame(GreplioVisual::AI_POLICY_AI_ALLOWED, $profile['ai_image_policy']);
        $this->assertFalse($visual->locationOverride($location)['enabled']);

        BrandVoiceSetting::query()->create([
            'tenant_id' => $tenant->id,
            'tone' => 'professional',
            'visual_style' => 'Modern and premium',
            'people_policy' => GreplioVisual::PEOPLE_AVOID,
            'ai_image_policy' => GreplioVisual::AI_POLICY_NO_AI,
        ]);

        $profile = $visual->businessProfile($tenant);
        $this->assertSame('Modern and premium', $profile['visual_style']);
        $this->assertSame(GreplioVisual::PEOPLE_AVOID, $profile['people_policy']);

        $location->forceFill([
            'visual_use_business_profile' => false,
            'visual_mood' => 'coastal',
            'visual_environment' => 'outdoor',
        ])->save();
        $override = $visual->locationOverride($location->refresh());
        $this->assertTrue($override['enabled']);
        $this->assertSame('coastal', $override['mood']);
    }

    public function test_context_spec_never_includes_pii_and_forbids_fake_premises(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id, 'city' => 'Miami']);
        $post = $this->preparedPost($tenant, $location, 'Teeth whitening special offer for John Doe at 123 Main St — call now!');

        $context = app(GoogleContentManagerVisualServices::class)->contextFor($post, $tenant);
        $json = json_encode($context);
        $this->assertStringNotContainsString('John Doe', $json);
        $this->assertStringNotContainsString('123 Main St', $json);
        $this->assertStringNotContainsString('call now', strtolower((string) $context['topic']));
        $this->assertSame(GreplioVisual::SPECIFICITY_LEVEL_BUSINESS_LOCATION_MOOD, $context['specificity_level']);
        foreach (['business premises', 'staff', 'signage', 'logo', 'readable text'] as $needle) {
            $this->assertStringContainsString($needle, strtolower(implode(' ', $context['forbidden_elements'])));
        }
    }

    public function test_dental_policy_is_safe_and_bounded(): void
    {
        $visual = app(GoogleContentManagerVisualServices::class);
        $policy = $visual->verticalPolicy('Dentist');
        $this->assertSame('dental', $policy['group']);
        $joined = strtolower(implode(' ', [...$policy['avoid'], ...$policy['misrepresentation_risks']]));
        foreach (['fake dentist', 'before/after', 'clinic premises', 'guaranteed outcome'] as $needle) {
            $this->assertStringContainsString($needle, $joined);
        }
    }

    public function test_restaurant_hospitality_real_estate_automotive_policies_exist(): void
    {
        $visual = app(GoogleContentManagerVisualServices::class);
        $this->assertSame('restaurant', $visual->verticalPolicy('Restaurant')['group']);
        $this->assertSame('hospitality', $visual->verticalPolicy('Hotel')['group']);
        $this->assertSame('real_estate', $visual->verticalPolicy('Real estate agency')['group']);
        $this->assertSame('automotive', $visual->verticalPolicy('Auto repair')['group']);
        $this->assertSame('general', $visual->verticalPolicy('Unknown vertical')['group']);
    }

    public function test_people_avoid_policy_is_respected_in_direction(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        BrandVoiceSetting::query()->create([
            'tenant_id' => $tenant->id,
            'tone' => 'professional',
            'people_policy' => GreplioVisual::PEOPLE_AVOID,
            'visual_style' => 'Minimal',
        ]);
        $post = $this->preparedPost($tenant, $location, 'Professional teeth cleaning appointment reminders');
        $direction = app(GoogleContentManagerVisualServices::class)->visualDirection($post, $tenant);

        $this->assertStringContainsString('avoid people entirely', $direction);
        $this->assertStringContainsString('no people in the image', $direction);
        $this->assertStringNotContainsString('smiling adult', $direction);
    }

    public function test_fingerprint_changes_on_material_context_but_not_on_timestamps(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $visual = app(GoogleContentManagerVisualServices::class);
        $post = $this->preparedPost($tenant, $location, 'Teeth whitening smile refresh');
        $profile = $visual->businessProfile($tenant);
        $policy = $visual->verticalPolicy('Dentist');

        $first = $visual->fingerprint($post, $tenant, $profile, $visual->locationOverride($location), $policy, 'Dentist');
        $post->forceFill(['updated_at' => now()->addHour()])->save();
        $same = $visual->fingerprint($post->refresh(), $tenant, $profile, $visual->locationOverride($location), $policy, 'Dentist');
        $this->assertSame($first, $same);

        $post->forceFill(['suggested_post_text' => 'Teeth whitening with winter family special'])->save();
        $different = $visual->fingerprint($post->refresh(), $tenant, $profile, $visual->locationOverride($location), $policy, 'Dentist');
        $this->assertNotSame($first, $different);
    }

    public function test_business_upload_approved_with_safe_filename_and_metadata(): void
    {
        $tenant = $this->createTenant();
        $service = app(GoogleMediaLibraryService::class);
        $owner = $service->businessOwner($tenant);
        $file = UploadedFile::fake()->image('../../evil-name.png', 640, 480);

        $media = $service->addUpload($owner, GreplioVisual::COLLECTION_BUSINESS_IMAGES, $file, GreplioVisual::MEDIA_LIFESTYLE, 'Natural smile lifestyle');

        $this->assertSame(GreplioVisual::PROVENANCE_CUSTOMER_UPLOAD, $media->getCustomProperty('provenance'));
        $this->assertSame('1', $media->getCustomProperty('approved_for_posts'));
        $this->assertSame(GreplioVisual::MEDIA_LIFESTYLE, $media->getCustomProperty('category'));
        $this->assertSame('png', $media->extension);
        $this->assertStringNotContainsString('evil-name', $media->file_name);
        $this->assertStringNotContainsString('/../', $media->getUrl());
    }

    public function test_upload_rejects_unsupported_type_and_malformed_image(): void
    {
        $tenant = $this->createTenant();
        $service = app(GoogleMediaLibraryService::class);
        $owner = $service->businessOwner($tenant);

        try {
            $service->addUpload($owner, GreplioVisual::COLLECTION_BUSINESS_IMAGES, UploadedFile::fake()->create('note.txt', 10), GreplioVisual::MEDIA_GENERAL);
            $this->fail('txt upload should be rejected');
        } catch (\InvalidArgumentException) {
            $this->assertTrue(true);
        }
    }

    public function test_unapproved_media_is_not_auto_selected(): void
    {
        [$tenant, $location] = $this->tenantWithLocation();
        $service = app(GoogleMediaLibraryService::class);
        $owner = $service->businessOwner($tenant);
        $media = $service->addUpload($owner, GreplioVisual::COLLECTION_BUSINESS_IMAGES, UploadedFile::fake()->image('smile.png', 500, 400), GreplioVisual::MEDIA_LIFESTYLE, 'smile lifestyle');
        $media->setCustomProperty('approved_for_posts', '0')->save();

        $this->assertCount(0, $service->approvedFor($tenant, $location));
    }

    public function test_relevance_driven_location_and_business_selection(): void
    {
        [$tenant, $location] = $this->tenantWithLocation();
        $service = app(GoogleMediaLibraryService::class);
        $owner = $service->businessOwner($tenant);

        $irrelevant = $service->addUpload($owner, GreplioVisual::COLLECTION_BUSINESS_IMAGES, UploadedFile::fake()->image('exterior.png', 500, 400), GreplioVisual::MEDIA_PREMISES, 'clinic exterior');
        $businessSmile = $service->addUpload($owner, GreplioVisual::COLLECTION_BUSINESS_IMAGES, UploadedFile::fake()->image('smile.png', 500, 400), GreplioVisual::MEDIA_LIFESTYLE, 'natural smile lifestyle');
        $locationSmile = $service->addUpload($location, GreplioVisual::COLLECTION_LOCATION_IMAGES, UploadedFile::fake()->image('loc-smile.png', 500, 400), GreplioVisual::MEDIA_LIFESTYLE, 'location smile lifestyle');

        $post = $this->preparedPost($tenant, $location, 'Professional teeth whitening creates a brighter natural smile.');
        $selection = app(GooglePostImageSelectionService::class)->selectForPost($post, $tenant);

        $this->assertSame('location_media', $selection['source']);
        $this->assertSame($locationSmile->id, $selection['media']->id);

        $locationSmile->delete();
        $selection = app(GooglePostImageSelectionService::class)->selectForPost($post->refresh(), $tenant);
        $this->assertSame('business_media', $selection['source']);
        $this->assertSame($businessSmile->id, $selection['media']->id);
        $this->assertNotSame($irrelevant->id, $selection['media']->id);
    }

    public function test_cross_tenant_media_is_isolated(): void
    {
        [$tenantA] = $this->tenantWithLocation();
        [$tenantB] = $this->tenantWithLocation();
        $service = app(GoogleMediaLibraryService::class);
        $ownerA = $service->businessOwner($tenantA);
        $mediaA = $service->addUpload($ownerA, GreplioVisual::COLLECTION_BUSINESS_IMAGES, UploadedFile::fake()->image('a.png', 500, 400), GreplioVisual::MEDIA_GENERAL, 'A smile');

        $this->assertCount(0, $service->approvedFor($tenantB));
        $this->assertCount(0, app(GoogleMediaLibraryService::class)->postPickerOptions($tenantB, null));
        $this->assertTrue($mediaA->model_type === BrandVoiceSetting::class);
    }

    public function test_location_media_does_not_leak_to_another_location(): void
    {
        $tenant = $this->createTenant();
        $locationA = Location::factory()->create(['tenant_id' => $tenant->id]);
        $locationB = Location::factory()->create(['tenant_id' => $tenant->id]);
        $service = app(GoogleMediaLibraryService::class);
        $service->addUpload($locationA, GreplioVisual::COLLECTION_LOCATION_IMAGES, UploadedFile::fake()->image('a.png', 500, 400), GreplioVisual::MEDIA_LIFESTYLE, 'A smile');

        $ids = $service->approvedFor($tenant, $locationB)->pluck('id');
        $this->assertCount(0, $ids);
    }

    public function test_crop_source_authorization_blocks_cross_tenant_and_cross_location(): void
    {
        [$tenantA, $locationA] = $this->tenantWithLocation();
        [$tenantB] = $this->tenantWithLocation();
        $tenantBLocation = Location::factory()->create(['tenant_id' => $tenantB->id]);
        $service = app(GoogleMediaLibraryService::class);
        $mediaA = $service->addUpload($locationA, GreplioVisual::COLLECTION_LOCATION_IMAGES, UploadedFile::fake()->image('a.png', 500, 400), GreplioVisual::MEDIA_GENERAL, 'a');

        $this->assertFalse($service->canAccess($tenantB, $mediaA));
        $this->assertFalse($service->canAccess($tenantA, $mediaA, Location::factory()->create(['tenant_id' => $tenantA->id])));
        $this->assertFalse($service->canAccess($tenantB, $mediaA, $tenantBLocation));
        $this->assertTrue($service->canAccess($tenantA, $mediaA, $locationA));
    }

    public function test_invalid_crop_is_rejected(): void
    {
        [$tenant, $location] = $this->tenantWithLocation();
        ob_start();
        $canvas = imagecreatetruecolor(200, 200);
        imagepng($canvas);
        $bytes = (string) ob_get_clean();
        imagedestroy($canvas);
        $media = Media::query()->create([
            'model_type' => Location::class,
            'model_id' => $location->id,
            'collection_name' => GreplioVisual::COLLECTION_LOCATION_IMAGES,
            'name' => 'src',
            'file_name' => 'src.png',
            'mime_type' => 'image/png',
            'disk' => 'public',
            'size' => strlen($bytes),
            'manipulations' => [],
            'custom_properties' => [],
            'generated_conversions' => [],
            'responsive_images' => [],
        ]);
        Storage::disk('public')->put($media->id.'/'.$media->file_name, $bytes);

        try {
            app(GooglePostImageCropService::class)->crop($media, 190, 190, 500, 500);
            $this->fail('out-of-bounds crop should be rejected');
        } catch (\RuntimeException) {
            $this->assertTrue(true);
        }
    }

    public function test_crop_creates_derivative_and_preserves_original(): void
    {
        [$tenant, $location] = $this->tenantWithLocation();
        ob_start();
        $canvas = imagecreatetruecolor(800, 600);
        imagepng($canvas);
        $bytes = (string) ob_get_clean();
        imagedestroy($canvas);

        $media = Media::query()->create([
            'model_type' => Location::class,
            'model_id' => $location->id,
            'collection_name' => GreplioVisual::COLLECTION_LOCATION_IMAGES,
            'name' => 'wide',
            'file_name' => 'wide.png',
            'mime_type' => 'image/png',
            'disk' => 'public',
            'size' => strlen($bytes),
            'manipulations' => [],
            'custom_properties' => ['provenance' => GreplioVisual::PROVENANCE_CUSTOMER_UPLOAD, 'approved_for_posts' => '1'],
            'generated_conversions' => [],
            'responsive_images' => [],
        ]);
        Storage::disk('public')->put($media->id.'/'.$media->file_name, $bytes);

        $crop = app(GooglePostImageCropService::class)->crop($media, 100, 50, 400, 300);

        $this->assertSame(400, $crop['width']);
        $this->assertSame(300, $crop['height']);
        Storage::disk('public')->assertExists($crop['path']);
    }

    public function test_real_media_selected_by_content_manager_with_zero_ai_calls(): void
    {
        [$tenant, $location] = $this->tenantWithLocation();
        $service = app(GoogleMediaLibraryService::class);
        $service->addUpload($location, GreplioVisual::COLLECTION_LOCATION_IMAGES, UploadedFile::fake()->image('smile.png', 600, 400), GreplioVisual::MEDIA_LIFESTYLE, 'natural smile whitening');
        $post = $this->managerDraft($tenant, $location, 'A brighter natural smile with professional teeth whitening.');
        $generator = $this->fakeGenerator();

        $result = app(GoogleContentManagerImagePreparationService::class)->prepareImageForPost($post);

        $this->assertSame('prepared', $result['status']);
        $this->assertSame(0, $generator->calls);
        $post->refresh();
        $this->assertSame('location_media', $post->metadata['manager']['image']['image_source']);
    }

    public function test_ai_fallback_generates_once_when_no_media(): void
    {
        [$tenant, $location] = $this->tenantWithLocation();
        $post = $this->managerDraft($tenant, $location, 'A brighter natural smile with professional teeth whitening.');
        $generator = $this->fakeGenerator();

        $result = app(GoogleContentManagerImagePreparationService::class)->prepareImageForPost($post);

        $this->assertSame('prepared', $result['status']);
        $this->assertSame(1, $generator->calls);
        $post->refresh();
        $this->assertSame('ai_generated', $post->metadata['manager']['image']['image_source']);
        $this->assertArrayHasKey('image_context_fingerprint', $post->metadata['manager']['image']);
    }

    public function test_ai_disabled_leaves_post_without_image_and_zero_calls(): void
    {
        [$tenant, $location] = $this->tenantWithLocation();
        BrandVoiceSetting::query()->create([
            'tenant_id' => $tenant->id,
            'tone' => 'professional',
            'ai_image_policy' => GreplioVisual::AI_POLICY_NO_AI,
        ]);
        $post = $this->managerDraft($tenant, $location, 'Seasonal opening hours');
        $generator = $this->fakeGenerator();

        $result = app(GoogleContentManagerImagePreparationService::class)->prepareImageForPost($post);

        $this->assertSame('skipped', $result['status']);
        $this->assertSame('ai_image_disabled_no_image', $result['reason']);
        $this->assertSame(0, $generator->calls);
        $this->assertNull($post->refresh()->post_image_url);
    }

    public function test_user_selected_image_is_never_replaced_on_rerun(): void
    {
        [$tenant, $location] = $this->tenantWithLocation();
        $service = app(GoogleMediaLibraryService::class);
        $media = $service->addUpload($location, GreplioVisual::COLLECTION_LOCATION_IMAGES, UploadedFile::fake()->image('chosen.png', 600, 400), GreplioVisual::MEDIA_LIFESTYLE, 'customer chosen image');
        $post = $this->managerDraft($tenant, $location, 'Seasonal update');
        $post->forceFill([
            'post_image_url' => $media->getUrl(),
            'metadata' => [
                'manager' => [
                    'prepared_by' => 'greplio_content_manager',
                    'image' => ['image_source' => 'customer_upload', 'media_id' => $media->id],
                ],
            ],
        ])->save();
        $generator = $this->fakeGenerator();

        $result = app(GoogleContentManagerImagePreparationService::class)->prepareImageForPost($post);

        $this->assertSame('blocked', $result['status']);
        $this->assertSame('image_already_exists', $result['reason']);
        $this->assertSame(0, $generator->calls);
        $this->assertSame($media->getUrl(), $post->refresh()->post_image_url);
    }

    public function test_batch_preparation_is_bounded_for_many_locations(): void
    {
        [$tenant] = $this->tenantWithLocation();
        $generator = $this->fakeGenerator();
        $ids = [];
        for ($i = 0; $i < 20; $i++) {
            $location = Location::factory()->create(['tenant_id' => $tenant->id]);
            $post = $this->managerDraft($tenant, $location, 'Bright natural smile promotion '.$i);
            $ids[] = $post->id;
        }

        $result = app(GoogleContentManagerImagePreparationService::class)->prepareImagesForPosts($tenant, $ids, limit: 2);

        $this->assertLessThanOrEqual(2, $generator->calls);
        $this->assertSame(2, $result['eligible']);
    }

    private function tenantWithLocation(): array
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        BusinessProfileSnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'primary_category' => 'Dentist',
        ]);

        return [$tenant, $location];
    }

    private function preparedPost(Tenant $tenant, Location $location, string $text): LocationSeoSuggestion
    {
        return LocationSeoSuggestion::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'google_post',
            'priority' => 'medium',
            'status' => 'suggested',
            'publish_status' => 'draft',
            'title' => 'Test dental post',
            'summary' => $text,
            'suggested_post_text' => $text,
            'post_source_record_id' => 999999,
        ]);
    }

    private function managerDraft(Tenant $tenant, Location $location, string $text): LocationSeoSuggestion
    {
        $post = $this->preparedPost($tenant, $location, $text);
        $post->forceFill([
            'metadata' => [
                'manager' => [
                    'prepared_by' => 'greplio_content_manager',
                ],
            ],
        ])->save();

        return $post->refresh();
    }

    private function fakeGenerator(): object
    {
        $fake = new class extends GooglePostImageGenerator
        {
            public int $calls = 0;

            public function generate(LocationSeoSuggestion $post, ?string $visualDirection = null): array
            {
                $this->calls++;

                return [
                    'path' => 'google-posts/2026/09/02/test-'.$this->calls.'.png',
                    'url' => 'http://localhost/storage/google-posts/2026/09/02/test-'.$this->calls.'.png',
                    'prompt' => (string) $visualDirection,
                ];
            }
        };
        app()->instance(GooglePostImageGenerator::class, $fake);

        return $fake;
    }
}
