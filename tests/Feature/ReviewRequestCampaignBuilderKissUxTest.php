<?php

namespace Tests\Feature;

use App\Constants\ReviewRequestCampaignStatus;
use App\Constants\ReviewRequestChannel;
use App\Constants\ReviewRequestRecipientStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\ReviewRequestCampaigns\Pages\CreateReviewRequestCampaign;
use App\Filament\Dashboard\Resources\ReviewRequestCampaigns\Pages\EditReviewRequestCampaign;
use App\Filament\Dashboard\Resources\ReviewRequestCampaigns\ReviewRequestCampaignResource;
use App\Filament\Dashboard\Resources\ReviewRequestSendingSettings\Pages\EditReviewRequestSendingSetting;
use App\Models\Location;
use App\Models\ReviewRequestCampaign;
use App\Models\ReviewRequestRecipient;
use App\Models\ReviewRequestSendingSetting;
use App\Models\ReviewRequestTemplate;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\ReviewRequestCampaignCustomerStateService;
use App\Services\Greplio\ReviewRequestCampaignService;
use App\Services\Greplio\ReviewRequestComplianceValidator;
use App\Services\Greplio\ReviewRequestDefaultTemplateService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;

/**
 * Step 32B — focused coverage for the KISS campaign builder: a customer never
 * has to understand SMTP, Twilio, templates, merge tags, review-link URLs or
 * Greplio's internal state to create and send a review request.
 */
class ReviewRequestCampaignBuilderKissUxTest extends FeatureTest
{
    /**
     * @return array{0: Tenant, 1: User, 2: Location}
     */
    private function actor(bool $emailReady = true): array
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
            'name' => 'Berăria Veche',
            'google_maps_url' => 'https://maps.google.com/?cid=12345',
        ]);

        $setting = $emailReady
            ? ReviewRequestSendingSetting::factory()->readyForEmail()->create([
                'tenant_id' => $tenant->id,
                'from_name' => 'Tenant Reviews',
                'from_email' => 'reviews@tenant.test',
            ])
            : ReviewRequestSendingSetting::factory()->create(['tenant_id' => $tenant->id]);
        $tenant->setRelation('reviewRequestSendingSetting', $setting);

        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        return [$tenant, $user, $location];
    }

    private function attachEligibleCustomer(ReviewRequestCampaign $campaign, Tenant $tenant, Location $location, string $email = 'customer@example.test'): void
    {
        $recipient = ReviewRequestRecipient::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'email' => $email,
            'email_consent' => true,
        ]);

        app(ReviewRequestCampaignService::class)->attachRecipient($campaign, $recipient);
    }

    public function test_campaign_name_is_created_automatically_and_only_renamable_under_advanced(): void
    {
        [$tenant, , $location] = $this->actor();

        $this->assertSame(
            'Review request — Berăria Veche — '.now()->format('M Y'),
            app(ReviewRequestCampaignService::class)->suggestedName($location),
        );

        $component = Livewire::test(CreateReviewRequestCampaign::class)
            ->fillForm([
                'name' => null,
                'location_id' => $location->id,
                'channel' => ReviewRequestChannel::EMAIL,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $campaign = ReviewRequestCampaign::query()->where('tenant_id', $tenant->id)->latest('id')->firstOrFail();

        $this->assertNotSame('', (string) $campaign->name);
        $this->assertStringContainsString('Review request —', (string) $campaign->name);
        $this->assertStringContainsString('Berăria Veche', (string) $campaign->name);
        $this->assertStringContainsString(now()->format('M Y'), (string) $campaign->name);

        $component->assertRedirect(ReviewRequestCampaignResource::getUrl('edit', ['record' => $campaign]));

        /* The name field lives under Advanced, never in the normal flow. */
        Livewire::test(CreateReviewRequestCampaign::class)
            ->fillForm(['location_id' => $location->id])
            ->assertSee('Advanced')
            ->assertSee('Internal campaign name')
            ->assertSee('Greplio names the campaign automatically. Rename it only for your own reporting.');
    }

    public function test_raw_review_url_is_hidden_from_the_normal_campaign_flow(): void
    {
        [, , $location] = $this->actor();

        Livewire::test(CreateReviewRequestCampaign::class)
            ->fillForm(['location_id' => $location->id])
            ->assertSee('Google review link')
            ->assertSee('Ready ✓')
            ->assertDontSee('search.google.com/local/writereview')
            ->assertDontSee('Review link preview');

        $locationWithoutLink = Location::factory()->create([
            'tenant_id' => Filament::getTenant()->id,
            'name' => 'No Link Bar',
            'google_maps_url' => null,
        ]);

        Livewire::test(CreateReviewRequestCampaign::class)
            ->fillForm(['location_id' => $locationWithoutLink->id])
            ->assertSee('Google review link')
            ->assertSee('Needs setup')
            ->assertSee('Fix review link');

        /* The raw controls survive under Advanced. */
        Livewire::test(CreateReviewRequestCampaign::class)
            ->fillForm(['location_id' => $locationWithoutLink->id])
            ->assertSee('QR review asset')
            ->assertSee('Custom review link')
            ->assertSee('Message variables');
    }

    public function test_default_message_is_ready_without_selecting_a_template(): void
    {
        [$tenant, , $location] = $this->actor();

        Livewire::test(CreateReviewRequestCampaign::class)
            ->fillForm(['location_id' => $location->id, 'channel' => ReviewRequestChannel::EMAIL])
            ->assertSet('data.subject', 'How was your experience at {{Location Name}}?')
            ->assertSet('data.message_body', fn (?string $body): bool => is_string($body) && str_contains($body, '{{Review Link}}'))
            ->assertSee('Greplio replaces the customer name and review link for every recipient.')
            /* The preview shows the customer-facing message, not merge tags. */
            ->assertSee('Leave a review')
            ->assertSee('Thank you for visiting');

        $default = app(ReviewRequestDefaultTemplateService::class)->defaultFor($tenant, ReviewRequestChannel::EMAIL, $location->id);

        $this->assertNotNull($default['template_id']);
        $this->assertStringContainsString('{{Review Link}}', $default['body']);
    }

    public function test_zero_recipient_campaign_cannot_send(): void
    {
        [$tenant, , $location] = $this->actor();
        $campaign = ReviewRequestCampaign::factory()->create([
            'location_id' => $location->id,
            'eligible_recipients_count' => 0,
        ]);

        $summary = app(ReviewRequestCampaignCustomerStateService::class)->builderSummary($campaign->fresh(), $tenant->fresh());

        $this->assertFalse($summary['is_ready']);
        $this->assertSame('Add customers', $summary['primary']['label']);
        $this->assertSame(ReviewRequestCampaignCustomerStateService::ACTION_ADD_CUSTOMERS, $summary['primary']['action']);

        Livewire::test(EditReviewRequestCampaign::class, ['record' => $campaign->id])
            ->assertSee('Needs attention')
            ->assertSee('No customers selected yet')
            ->assertSee('Add customers')
            ->assertDontSee('Ready to send');
    }

    public function test_state_based_primary_action_and_no_duplicate_save_or_preview_controls(): void
    {
        [$tenant, , $location] = $this->actor();

        $needsCustomers = ReviewRequestCampaign::factory()->create([
            'location_id' => $location->id,
            'eligible_recipients_count' => 0,
        ]);

        $withCustomers = ReviewRequestCampaign::factory()->create([
            'location_id' => $location->id,
            'eligible_recipients_count' => 4,
        ]);
        $this->attachEligibleCustomer($withCustomers, $tenant, $location);

        $state = app(ReviewRequestCampaignCustomerStateService::class);

        $this->assertSame('Add customers', $state->builderSummary($needsCustomers->fresh(), $tenant->fresh())['primary']['label']);
        $this->assertSame('Review & send', $state->builderSummary($withCustomers->fresh(), $tenant->fresh())['primary']['label']);
    }

    public function test_builder_shows_no_duplicate_save_or_preview_controls(): void
    {
        [$tenant, , $location] = $this->actor();
        $campaign = ReviewRequestCampaign::factory()->create([
            'location_id' => $location->id,
            'eligible_recipients_count' => 1,
        ]);
        $this->attachEligibleCustomer($campaign, $tenant, $location);

        $page = Livewire::test(EditReviewRequestCampaign::class, ['record' => $campaign->id])->assertOk();
        $html = $page->html();

        /* Exactly one visible header action for reviewing the message. */
        $visibleHeaderActions = collect($page->instance()->getCachedHeaderActions())
            ->filter(fn ($action): bool => $action->isVisible()
                && ! str_contains((string) (($action->getExtraAttributes() ?? [])['class'] ?? ''), 'hidden'))
            ->map(fn ($action): string => (string) $action->getLabel())
            ->values()
            ->all();

        $this->assertSame(['Preview', 'Settings', 'More'], $visibleHeaderActions);
        $this->assertStringNotContainsString('Quick actions', $html);
        $this->assertStringNotContainsString('saveHeader', file_get_contents(
            app_path('Filament/Dashboard/Resources/ReviewRequestCampaigns/Pages/EditReviewRequestCampaign.php')
        ));
    }

    public function test_smtp_and_twilio_terminology_is_absent_from_the_normal_campaign_workflow(): void
    {
        [$tenant, , $location] = $this->actor(emailReady: false);
        $campaign = ReviewRequestCampaign::factory()->create([
            'location_id' => $location->id,
            'eligible_recipients_count' => 1,
        ]);
        $this->attachEligibleCustomer($campaign, $tenant, $location);

        $editHtml = Livewire::test(EditReviewRequestCampaign::class, ['record' => $campaign->id])
            ->assertSee('Email sending needs setup')
            ->assertSee('Set up email')
            ->assertOk()
            ->html();

        foreach (['SMTP', 'Twilio', 'Messaging Service SID', 'auth token'] as $term) {
            $this->assertStringNotContainsString($term, $editHtml);
        }

        $createHtml = Livewire::test(CreateReviewRequestCampaign::class)
            ->fillForm(['location_id' => $location->id])
            ->assertOk()
            ->html();

        foreach (['SMTP', 'Twilio'] as $term) {
            $this->assertStringNotContainsString($term, $createHtml);
        }
    }

    public function test_compliance_blocker_is_contextual_and_not_repeated(): void
    {
        [$tenant, , $location] = $this->actor();
        ReviewRequestSendingSetting::query()->where('tenant_id', $tenant->id)->update(['compliance_acknowledged_at' => null]);
        $tenant->refresh()->load('reviewRequestSendingSetting');

        $campaign = ReviewRequestCampaign::factory()->create([
            'location_id' => $location->id,
            'eligible_recipients_count' => 1,
        ]);
        $this->attachEligibleCustomer($campaign, $tenant, $location);

        $summary = app(ReviewRequestCampaignCustomerStateService::class)->builderSummary($campaign->fresh(), $tenant->fresh());

        $this->assertFalse($summary['is_ready']);
        $this->assertSame('Review permissions', $summary['primary']['label']);
        $this->assertSame('Permission rules need acknowledgement', collect($summary['lines'])->firstWhere('ready', false)['label'] ?? null);

        Livewire::test(EditReviewRequestCampaign::class, ['record' => $campaign->id])
            ->assertSee('Review permissions')
            ->assertSee('Requests are sent only to selected customers with permission.')
            /* The repeated how-to-send instruction block is gone. */
            ->assertDontSee('Email requires your SMTP sender settings.')
            ->assertDontSee('SMS requires your Twilio sender settings.')
            ->assertDontSee('Do not ask only happy customers, do not offer incentives');
    }

    public function test_advanced_keeps_every_existing_capability(): void
    {
        [$tenant, , $location] = $this->actor();
        $campaign = ReviewRequestCampaign::factory()->create([
            'location_id' => $location->id,
            'eligible_recipients_count' => 1,
        ]);

        Livewire::test(EditReviewRequestCampaign::class, ['record' => $campaign->id])
            ->assertSee('Advanced')
            ->assertSee('Internal campaign name')
            ->assertSee('Message template')
            ->assertSee('QR review asset')
            ->assertSee('Custom review link')
            ->assertSee('Message variables')
            ->assertSee('Use {{Review Link}}')
            ->assertSee('Preview');

        /* The template catalogue is still reachable and still enforced. */
        app(ReviewRequestDefaultTemplateService::class)->ensureForTenant($tenant);

        $this->assertNotEmpty(
            app(ReviewRequestDefaultTemplateService::class)->optionsFor($tenant, ReviewRequestChannel::EMAIL, $location->id)
        );
    }

    public function test_consent_and_send_gates_are_unchanged(): void
    {
        [$tenant, , $location] = $this->actor();
        $campaign = ReviewRequestCampaign::factory()->create([
            'location_id' => $location->id,
            'eligible_recipients_count' => 1,
        ]);
        $this->attachEligibleCustomer($campaign, $tenant, $location, 'no-consent@example.test');

        /* Remove consent → the campaign can no longer send. */
        ReviewRequestRecipient::query()
            ->where('tenant_id', $tenant->id)
            ->where('email', 'no-consent@example.test')
            ->update(['email_consent' => false]);

        $readiness = app(ReviewRequestCampaignService::class)->validateReadiness($campaign->fresh());

        $this->assertFalse($readiness['is_ready']);
        $this->assertSame(0, $readiness['selected_eligible_leads_count']);
        $this->assertContains('No selected eligible leads', $readiness['errors']);

        /* The builder says "Needs attention" and never offers a send CTA. */
        Livewire::test(EditReviewRequestCampaign::class, ['record' => $campaign->id])
            ->assertSee('Needs attention')
            ->assertDontSee('Ready to send');
    }

    public function test_completed_campaign_remains_read_only_for_sending(): void
    {
        [$tenant, , $location] = $this->actor();
        $campaign = ReviewRequestCampaign::factory()->create([
            'location_id' => $location->id,
            'status' => ReviewRequestCampaignStatus::COMPLETED,
            'sent_count' => 3,
            'last_sent_at' => now()->subDay(),
        ]);

        Livewire::test(EditReviewRequestCampaign::class, ['record' => $campaign->id])
            /* A completed campaign has no send surface and no send CTA at all. */
            ->assertDontSee('Review & send')
            ->assertDontSee('Ready to send');

        $this->assertFalse(app(ReviewRequestCampaignService::class)->validateReadiness($campaign)['is_ready']);
        $this->assertSame('View results', ReviewRequestCampaignResource::customerState($campaign->fresh())['action_label']);
    }

    public function test_builder_renders_make_no_provider_calls_and_send_nothing(): void
    {
        Http::fake();
        Mail::fake();

        [$tenant, , $location] = $this->actor();
        $campaign = ReviewRequestCampaign::factory()->create([
            'location_id' => $location->id,
            'eligible_recipients_count' => 1,
        ]);
        $this->attachEligibleCustomer($campaign, $tenant, $location);
        $campaignRecipient = $campaign->refresh()->campaignRecipients()->firstOrFail();

        Livewire::test(CreateReviewRequestCampaign::class)
            ->fillForm(['location_id' => $location->id])
            ->assertOk();
        Livewire::test(EditReviewRequestCampaign::class, ['record' => $campaign->id])->assertOk();
        Livewire::test(EditReviewRequestCampaign::class, ['record' => $campaign->id])
            ->mountAction('preview')
            ->assertOk();

        Http::assertNothingSent();
        Mail::assertNothingSent();
        $this->assertSame(ReviewRequestRecipientStatus::PENDING, $campaignRecipient->refresh()->status);
        $this->assertSame(0, (int) $campaign->refresh()->sent_count);
    }

    public function test_channel_change_refreshes_the_prepared_message_for_sms(): void
    {
        [, , $location] = $this->actor();

        Livewire::test(CreateReviewRequestCampaign::class)
            ->fillForm(['location_id' => $location->id, 'channel' => ReviewRequestChannel::EMAIL])
            ->set('data.channel', ReviewRequestChannel::SMS)
            ->assertSet('data.subject', null)
            ->assertSet('data.message_body', fn (?string $body): bool => is_string($body) && str_contains($body, 'Reply STOP to opt out.'));
    }

    public function test_optional_sms_says_not_connected_instead_of_an_error(): void
    {
        [$tenant] = $this->actor();

        $setting = ReviewRequestSendingSetting::query()->where('tenant_id', $tenant->id)->firstOrFail();

        Livewire::test(EditReviewRequestSendingSetting::class, ['record' => $setting->id])
            ->assertSee('SMS — optional')
            ->assertSee('Not connected')
            ->assertSee('Optional — connect SMS if you also want to send text-message review requests.')
            ->assertDontSee('Missing required fields');
    }

    public function test_compliance_validator_still_rejects_unsafe_wording(): void
    {
        [, , $location] = $this->actor();

        $validator = app(ReviewRequestComplianceValidator::class);

        $unsafe = $validator->validateTemplate(
            'Please leave us a 5-star review and get a free coffee.',
            'How was your experience?',
            null,
            ReviewRequestChannel::EMAIL,
        );
        $this->assertFalse($unsafe['valid']);

        $safe = $validator->validateTemplate(ReviewRequestTemplate::SAFE_DEFAULT_BODY, 'How was your experience?', null, ReviewRequestChannel::EMAIL);
        $this->assertTrue($safe['valid']);

        /* The builder never bypasses the validator when creating. */
        $this->expectException(\InvalidArgumentException::class);

        Livewire::test(CreateReviewRequestCampaign::class)
            ->fillForm([
                'location_id' => $location->id,
                'channel' => ReviewRequestChannel::EMAIL,
                'message_body' => 'Please leave us a 5-star review and get a free coffee.',
            ])
            ->call('create');
    }
}
