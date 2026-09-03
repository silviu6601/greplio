<?php

namespace Tests\Feature;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\GooglePosts\Pages\CreateGooglePost;
use App\Filament\Dashboard\Resources\GooglePosts\Pages\EditGooglePost;
use App\Models\Location;
use App\Models\LocationSeoSuggestion;
use App\Models\Tenant;
use App\Models\User;
use Filament\Facades\Filament;
use Livewire\Livewire;

/**
 * Regression: a manual Google Post draft saved without an internal title must
 * not crash with a database NOT NULL error. The create page derives a title
 * from the post text and falls back to a safe neutral title.
 */
class GooglePostManualCreateTitleFixTest extends FeatureTest
{
    public function test_manual_create_without_title_saves_draft_with_derived_title(): void
    {
        [$tenant, $user] = $this->dashboardActor();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        Livewire::test(CreateGooglePost::class)
            ->fillForm([
                'location_id' => $location->id,
                'post_type' => 'update',
                'language_code' => 'en',
                'suggested_post_text' => 'Demo post created by QA automation to verify the Google publishing workflow.',
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('location_seo_suggestions', [
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'publish_status' => 'draft',
            'title' => 'Demo post created by QA automation to verify the Google publishing workflow.',
        ]);
    }

    public function test_manual_create_without_text_uses_safe_fallback_title(): void
    {
        [$tenant, $user] = $this->dashboardActor();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        Livewire::test(CreateGooglePost::class)
            ->fillForm([
                'location_id' => $location->id,
                'post_type' => 'update',
                'language_code' => 'en',
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('location_seo_suggestions', [
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'title' => 'Google post update',
        ]);
    }

    public function test_edit_schedule_with_empty_payload_is_rejected_without_500(): void
    {
        [$tenant, $user] = $this->dashboardActor();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $post = LocationSeoSuggestion::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'google_post',
            'priority' => 'medium',
            'status' => 'suggested',
            'publish_status' => 'draft',
            'title' => 'Schedule QA draft',
            'summary' => 'Schedule QA draft copy',
            'suggested_post_text' => 'Schedule QA draft copy for the empty-payload regression.',
        ]);

        Livewire::test(EditGooglePost::class, ['record' => $post->id])
            ->call('schedule')
            ->assertNotified('Could not schedule post.');

        $this->assertDatabaseHas('location_seo_suggestions', [
            'id' => $post->id,
            'publish_status' => 'draft',
            'scheduled_for' => null,
        ]);
    }

    /**
     * @return array{0: Tenant, 1: User}
     */
    private function dashboardActor(): array
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
        ]);
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        return [$tenant, $user];
    }
}
