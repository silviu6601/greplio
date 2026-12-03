<?php

namespace Tests\Feature;

use App\Models\BusinessFact;
use App\Models\Location;
use App\Models\User;
use App\Services\BusinessManager\BusinessRequestService;
use App\Services\LocationAccessService;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;

class TypedAdaptiveReviewTest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        BusinessFact::query()->delete();
        Queue::fake();
        Mail::fake();
        Notification::fake();
        config()->set('mail.default', 'array');
    }

    public function test_phone_website_and_enum_values_are_validated_and_persisted(): void
    {
        [$location, $manager] = $this->connectedLocation();
        $request = app(BusinessRequestService::class)->create(
            $location,
            'adaptive_profile_review',
            'I need a few details.',
            [
                'input_type' => 'adaptive_review',
                'items' => [
                    [
                        'id' => 'phone',
                        'kind' => 'fact_confirmation',
                        'field' => 'primary_phone',
                        'title' => 'Primary phone',
                        'input_type' => 'phone',
                        'fact_key' => 'primary_phone',
                        'options' => ['yes', 'no', 'not_sure', 'defer'],
                        'yes_value' => ['value' => null],
                        'no_value' => ['provided' => false],
                    ],
                    [
                        'id' => 'website',
                        'kind' => 'fact_confirmation',
                        'field' => 'website',
                        'title' => 'Website',
                        'input_type' => 'url',
                        'fact_key' => 'website',
                        'options' => ['yes', 'no', 'not_sure', 'defer'],
                        'yes_value' => ['value' => null],
                        'no_value' => ['provided' => false],
                    ],
                    [
                        'id' => 'payments',
                        'kind' => 'fact_confirmation',
                        'field' => 'attributes',
                        'title' => 'Payments',
                        'input_type' => 'enum',
                        'fact_key' => 'attribute:payments',
                        'options' => ['yes', 'no', 'not_sure', 'defer'],
                        'allowed_values' => ['cash', 'card'],
                        'yes_value' => ['confirmed_state' => true],
                    ],
                ],
            ],
        );
        $recipient = $request->recipients()->where('user_id', $manager->id)->firstOrFail();
        $url = app(BusinessRequestService::class)->secureUrl($recipient);

        $this->post($url, [
            'items' => [
                'phone' => ['decision' => 'yes', 'phone' => '14085550123'],
                'website' => ['decision' => 'yes', 'url' => 'https://example.com'],
                'payments' => ['decision' => 'yes', 'value' => 'card'],
            ],
        ])->assertSessionHasNoErrors();

        $this->assertSame('14085550123', BusinessFact::where('key', 'primary_phone')->current()->firstOrFail()->value['text']);
        $this->assertSame('https://example.com', BusinessFact::where('key', 'website')->current()->firstOrFail()->value['uri']);
        $this->assertSame('card', BusinessFact::where('key', 'attribute:payments')->current()->firstOrFail()->value['value']);
    }

    public function test_invalid_phone_and_unsupported_enum_are_rejected(): void
    {
        $this->withExceptionHandling();

        [$location, $manager] = $this->connectedLocation();
        $request = app(BusinessRequestService::class)->create(
            $location,
            'adaptive_profile_review',
            'I need a few details.',
            [
                'input_type' => 'adaptive_review',
                'items' => [
                    [
                        'id' => 'phone',
                        'kind' => 'fact_confirmation',
                        'field' => 'primary_phone',
                        'input_type' => 'phone',
                        'fact_key' => 'primary_phone',
                        'options' => ['yes', 'no', 'not_sure', 'defer'],
                        'yes_value' => ['value' => null],
                    ],
                    [
                        'id' => 'payments',
                        'kind' => 'fact_confirmation',
                        'field' => 'attributes',
                        'input_type' => 'enum',
                        'fact_key' => 'attribute:payments',
                        'options' => ['yes', 'no', 'not_sure', 'defer'],
                        'allowed_values' => ['cash', 'card'],
                        'yes_value' => ['confirmed_state' => true],
                    ],
                ],
            ],
        );
        $url = app(BusinessRequestService::class)->secureUrl($request->recipients()->where('user_id', $manager->id)->firstOrFail());

        $this->post($url, [
            'items' => [
                'phone' => ['decision' => 'yes', 'phone' => 'not-a-phone'],
                'payments' => ['decision' => 'yes', 'value' => 'card'],
            ],
        ])->assertSessionHasErrors('items.phone.phone');

        $this->post($url, [
            'items' => [
                'phone' => ['decision' => 'yes', 'phone' => '14085550123'],
                'payments' => ['decision' => 'yes', 'value' => 'bitcoin'],
            ],
        ])->assertSessionHasErrors('items.payments.value');
    }

    public function test_media_decision_requires_an_actual_upload(): void
    {
        $this->withExceptionHandling();

        [$location, $manager] = $this->connectedLocation();
        $request = app(BusinessRequestService::class)->create(
            $location,
            'adaptive_profile_review',
            'Could you send me a photo?',
            [
                'input_type' => 'adaptive_review',
                'items' => [[
                    'id' => 'photo',
                    'kind' => 'fact_confirmation',
                    'field' => 'media',
                    'input_type' => 'media',
                    'fact_key' => 'media',
                    'options' => ['yes', 'not_sure', 'defer'],
                    'yes_value' => ['provided' => true],
                ]],
            ],
        );
        $url = app(BusinessRequestService::class)->secureUrl($request->recipients()->where('user_id', $manager->id)->firstOrFail());

        $this->post($url, ['items' => ['photo' => ['decision' => 'yes']]])
            ->assertSessionHasErrors('items.photo.media');
    }

    /**
     * @return array{0: Location, 1: User}
     */
    private function connectedLocation(): array
    {
        $tenant = $this->createTenant();
        $manager = $this->createUser($tenant);
        $this->giveTenantRole($tenant, $manager, 'admin');
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Harbor & Bean Coffee Co.',
            'bundle_team_id' => 'team-'.uniqid(),
            'google_account_id' => 'account-1',
            'google_location_id' => 'accounts/1/locations/2',
            'google_location_name' => 'Harbor & Bean Coffee Co.',
            'google_connection_status' => 'connected',
            'google_connected_at' => now(),
        ]);
        app(LocationAccessService::class)->assign($manager, $location);

        return [$location, $manager];
    }
}
