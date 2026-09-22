<?php

namespace Tests\Feature;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\ReviewRequestCampaigns\Pages\CreateReviewRequestCampaign;
use App\Filament\Dashboard\Resources\ReviewRequestCampaigns\Pages\EditReviewRequestCampaign;
use App\Filament\Dashboard\Resources\ReviewRequestCampaigns\Pages\ListReviewRequestCampaigns;
use App\Filament\Dashboard\Resources\ReviewRequestCampaigns\ReviewRequestCampaignResource;
use App\Models\Location;
use App\Models\ReviewRequestCampaign;
use App\Models\ReviewRequestTemplate;
use Filament\Facades\Filament;
use Livewire\Livewire;

class ReviewRequestCampaignProfessionalFlowTest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.greplio.review_request_sending.enabled', true);
    }

    public function test_review_requests_index_has_clear_actions(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEW_REQUESTS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_REQUESTS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_REQUEST_SETTINGS,
        ]);

        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        Livewire::test(ListReviewRequestCampaigns::class)
            ->assertSee('Review Requests')
            ->assertSee('New campaign')
            ->assertSee('Sending setup')
            ->assertSee('Export All Leads')
            /* SMS is optional: no warning cards, one compact setup banner only. */
            ->assertDontSee('Email is not ready')
            ->assertDontSee('SMS is not ready')
            ->assertSee('Connect email to start sending review requests.');
    }

    public function test_builder_title_subtitle_and_readiness_checklist_are_clear(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEW_REQUESTS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_REQUESTS,
            TenancyPermissionConstants::PERMISSION_SEND_REVIEW_REQUESTS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_REQUEST_SETTINGS,
        ]);
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Bar New York 777',
        ]);
        $campaign = ReviewRequestCampaign::factory()->create([
            'location_id' => $location->id,
            'name' => 'q1',
            'channel' => 'email',
        ]);

        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        Livewire::test(EditReviewRequestCampaign::class, ['record' => $campaign->id])
            ->assertSee('Build Campaign: q1')
            ->assertSee('Email campaign for Bar New York 777')
            ->assertSee('Customers')
            ->assertSee('Review & send')
            ->assertSee('Email sending needs setup')
            ->assertSee('Requests are sent only to selected customers with permission.')
            ->assertSee('Preview')
            ->assertSee('Settings')
            ->assertDontSee('Readiness checklist')
            ->assertDontSee('SMTP')
            ->assertDontSee('Twilio');
    }

    public function test_create_flow_validates_typed_name_location_and_derives_review_link(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEW_REQUESTS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_REQUESTS,
        ]);
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'google_maps_url' => 'https://maps.google.com/?cid=123',
        ]);

        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        $component = Livewire::test(CreateReviewRequestCampaign::class)
            ->fillForm([
                'name' => 'q1',
                'location_id' => $location->id,
                'channel' => 'email',
                'subject' => 'How was your experience?',
                'message_body' => ReviewRequestTemplate::SAFE_DEFAULT_BODY,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $campaign = ReviewRequestCampaign::query()
            ->where('tenant_id', $tenant->id)
            ->where('location_id', $location->id)
            ->where('name', 'q1')
            ->firstOrFail();

        $this->assertSame('https://maps.google.com/?cid=123', $campaign->review_url);
        $component->assertRedirect(ReviewRequestCampaignResource::getUrl('edit', ['record' => $campaign]));
    }
}
