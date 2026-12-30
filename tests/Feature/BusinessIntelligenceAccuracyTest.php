<?php

namespace Tests\Feature;

use App\Constants\GoogleConnectionStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\Location\GrowthOpportunities;
use App\Filament\Dashboard\Pages\Location\Overview;
use App\Models\BusinessFact;
use App\Models\BusinessPublicReview;
use App\Models\BusinessReview;
use App\Models\BusinessReviewImport;
use App\Models\BusinessTwinRun;
use App\Models\GrowthOpportunity;
use App\Models\Location;
use App\Models\ProfileSnapshot;
use App\Services\BusinessManager\AssessmentFactCheck;
use App\Services\BusinessManager\BusinessContextService;
use App\Services\BusinessTwin\BusinessIntelligenceContext;
use App\Services\BusinessTwin\BusinessRecommendations;
use App\Services\BusinessTwin\BusinessTwinSchedule;
use App\Services\BusinessTwin\BusinessTwinService;
use App\Services\GoogleBusiness\BundleSocialClient;
use App\Services\GoogleBusiness\BundleSocialException;
use App\Services\GoogleBusiness\GoogleBusinessConnectionService;
use App\Services\ProfileOptimization\ProfileRetentionService;
use App\Services\ReviewManager\ReviewIngestionService;
use App\Services\ReviewManager\SensitiveReviewGuard;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Livewire\Livewire;

class BusinessIntelligenceAccuracyTest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        BusinessTwinRun::query()->delete();
        Cache::flush();
        config()->set('services.bundle_social.enabled', false);
    }

    /** @param  array<string, mixed>  $normalized */
    private function location(array $normalized = [], ?int $tenantId = null): Location
    {
        $location = Location::factory()->create(['tenant_id' => $tenantId ?? $this->createTenant()->id]);
        $location->forceFill([
            'google_location_id' => 'g-'.$location->id, 'google_connection_status' => GoogleConnectionStatus::CONNECTED->value, 'bundle_team_id' => 'intelligence-team-'.$location->id,
        ])->save();
        ProfileSnapshot::factory()->create(['location_id' => $location->id, 'normalized' => $normalized + [
            'business_name' => 'Demo Dental', 'primary_phone' => '0746 401 137', 'website' => 'https://demo.test/', 'service_items' => [],
            'primary_category' => ['displayName' => 'Dental clinic', 'serviceTypes' => [['displayName' => 'Teeth whitening']]],
        ]]);

        return $location;
    }

    private function context(Location $location): array
    {
        return app(BusinessIntelligenceContext::class)->build($location);
    }

    public function test_a_category_suggestion_is_never_a_configured_service(): void
    {
        $location = $this->location();
        $services = $this->context($location)['services'];

        $this->assertSame([], $services['configured']);
        $this->assertSame(['Teeth whitening'], $services['category_suggestions']);
        $this->assertSame(['Teeth whitening'], $services['unconfirmed_candidates']);

        $this->mock(GoogleBusinessConnectionService::class, fn ($mock) => $mock->shouldReceive('locationChannelSelection')
            ->andReturn(['selected_channel' => ['id' => $location->google_location_id, 'name' => 'Demo Dental', 'address' => null, 'avatar_url' => null]]));
        app(BusinessContextService::class)->refresh($location, reuseFresh: false);
        $fact = fn (string $key) => $location->businessFacts()->current()->where('key', $key)->firstOrFail()->value;

        $this->assertSame(['items' => []], $fact('services'));
        $this->assertSame(['Teeth whitening'], $fact('category_service_suggestions')['items']);
        $this->assertSame('0746 401 137', $fact('primary_phone')['value']);
    }

    public function test_configured_services_stay_apart_from_suggestions(): void
    {
        $location = $this->location(['service_items' => [
            ['freeFormServiceItem' => ['label' => ['displayName' => 'Implants']]],
            ['structuredServiceItem' => ['serviceTypeId' => 'job_type_id:root_canal']],
        ]]);
        $services = $this->context($location)['services'];

        $this->assertSame(['Implants', 'Root canal'], $services['configured']);
        $this->assertSame(['Teeth whitening'], $services['category_suggestions']);
        $this->assertSame(['Implants', 'Root canal'], app(BusinessIntelligenceContext::class)->offeredServices($location));
    }

    public function test_a_known_phone_is_known_and_a_different_public_one_is_a_discrepancy(): void
    {
        $location = $this->location();
        app(BusinessTwinService::class)->recordProfile($location, ['place_id' => 'P'], ['title' => 'Demo Dental', 'phone' => '+40746401137'], now());
        $context = $this->context($location);

        $this->assertSame('0746 401 137', $context['contact']['phone']);
        $this->assertSame([], $context['source_discrepancies']);

        app(BusinessTwinService::class)->recordProfile($location, ['place_id' => 'P'], ['title' => 'Demo Dental', 'phone' => '+40700000000'], now()->addSecond());
        $this->assertSame('phone', $this->context($location)['source_discrepancies'][0]['field']);
    }

    public function test_an_owner_confirmation_survives_a_later_provider_reading(): void
    {
        $location = $this->location();
        $facts = app(BusinessContextService::class);
        $facts->putFact($location, 'website', ['url' => 'https://owner.test'], 'profile', BusinessFact::CUSTOMER_CONFIRMED, 'manager_question', 'Owner', now(), confirmedAt: now(), freshUntil: now()->addYear());
        $facts->putFact($location, 'website', ['url' => 'https://google.test'], 'profile', BusinessFact::VERIFIED_PROVIDER, 'read', 'Google', now(), freshUntil: now()->addHour());

        $this->assertSame(['url' => 'https://owner.test'], app(BusinessTwinService::class)->json($location)['owner_confirmed']->website['value']);
    }

    public function test_unknown_and_explicit_zero_review_totals_differ(): void
    {
        $location = $this->location();
        $twin = app(BusinessTwinService::class);

        $this->assertSame('unknown', $twin->recordReviews($location, ['items' => null, 'reviews_count' => null], 100, now())['coverage']);
        $this->assertNull($twin->latest($location)->review_summary['provider_total']);
        $this->assertSame('complete', $twin->recordReviews($location, ['items' => [], 'reviews_count' => 0], 10, now())['coverage']);
        $this->assertSame(0, $twin->latest($location)->review_summary['provider_total']);
        $this->assertSame('partial', $twin->recordReviews($location, ['items' => [], 'reviews_count' => 7], 10, now())['coverage']);
    }

    public function test_statements_that_contradict_the_evidence_are_removed(): void
    {
        $view = $this->context($this->location());
        $check = app(AssessmentFactCheck::class);
        $untrue = [
            'The business description and primary phone are unknown.',
            'Only one service is listed (Teeth whitening).',
            'Your clinic offers Teeth whitening.',
            'The clinic has no reviews.',
            'Add a website so patients can find you.',
        ];
        $true = [
            'No services are configured on your Google profile.',
            'Google suggests Teeth whitening for dental clinics; confirm whether you offer it.',
            'The business description is missing.',
            'Opening hours show seven days a week, please confirm them.',
        ];

        foreach ($untrue as $sentence) {
            $this->assertNotNull($check->contradicts($view, $sentence), $sentence);
        }
        foreach ($true as $sentence) {
            $this->assertNull($check->contradicts($view, $sentence), $sentence);
        }
        $output = $check->apply($view, ['summary' => 'No services are configured. The phone is unknown.', 'opportunities' => [['title' => 'Add a phone number', 'why_it_matters' => 'x']]]);
        $this->assertSame('No services are configured.', $output['summary']);
        $this->assertSame([], $output['opportunities']);
    }

    public function test_recommendations_keep_one_identity_and_the_owners_decision(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        $location = $this->location(tenantId: $tenant->id);
        $this->giveTenantRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);
        $service = app(BusinessRecommendations::class);
        $row = fn (string $title): array => ['topic' => 'services', 'title' => $title, 'why_it_matters' => 'Customers check first.', 'evidence_keys' => []];

        $service->sync($location, [$row('List your treatments'), ['topic' => 'phone', 'title' => 'Add a phone', 'why_it_matters' => 'x']], 'r1');
        $service->sync($location, [$row('Tell patients what you treat')], 'r2');
        $this->assertSame(1, GrowthOpportunity::query()->where('location_id', $location->id)->count());

        Livewire::test(Overview::class, ['location' => $location->id])->assertSee('Tell patients what you treat');
        $page = Livewire::test(GrowthOpportunities::class, ['location' => $location->id])->assertSee('Tell patients what you treat')->assertSee('Needs your answer');

        $page->call('decideRecommendation', GrowthOpportunity::query()->where('location_id', $location->id)->value('id'), 'rejected')->assertDontSee('Tell patients what you treat');
        $service->sync($location, [$row('List your treatments')], 'r3');
        $this->assertTrue($service->open($location)->isEmpty());

        $other = $this->location(tenantId: $tenant->id);
        $this->assertTrue($service->open($other)->isEmpty());
    }

    public function test_failed_operations_are_retried_alone_and_successful_ones_are_not_repeated(): void
    {
        $location = $this->location();
        $schedule = app(BusinessTwinSchedule::class);
        $run = fn (string $operation, string $status) => BusinessTwinRun::query()->create([
            'uuid' => (string) Str::uuid(), 'tenant_id' => $location->tenant_id, 'location_id' => $location->id, 'source' => 'dataforseo', 'operation' => $operation,
            'trigger' => 'daily', 'status' => $status, 'google_location_id' => $location->google_location_id, 'requested_at' => now(), 'completed_at' => now(),
        ]);
        $this->travelTo(now()->startOfDay()->addHours(12));
        $run('authorized_profile', 'completed');
        $run('public_profile', 'failed');
        $run('public_reviews', 'submit_unknown');
        $run('authorized_reviews', 'completed');

        $this->assertFalse($schedule->due($location), 'A fresh failure waits before it is tried again.');
        $this->travel(61)->minutes();
        $this->assertTrue($schedule->due($location));
        $this->assertSame(['public_profile'], array_keys($schedule->pending($location, now($schedule->timezone($location)))));
        $this->assertTrue($schedule->done($location, 'public_reviews'), 'An unknown submission is never resent.');

        $run('public_profile', 'failed');
        $run('public_profile', 'failed');
        $this->travel(61)->minutes();
        $this->assertFalse($schedule->due($location), 'Three failures wait for the next day.');
    }

    public function test_the_local_slot_holds_across_daylight_saving_changes(): void
    {
        $location = $this->location();
        app(BusinessTwinService::class)->recordProfile($location, ['place_id' => 'P'], ['title' => 'x', 'address_info' => ['country_code' => 'RO'], 'longitude' => 27.5], now());
        $schedule = app(BusinessTwinSchedule::class);
        $this->assertSame('Europe/Bucharest', $schedule->timezone($location));

        foreach (['2027-03-28', '2027-10-31'] as $day) {
            $this->travelTo($day.' 12:00:00');
            $this->assertTrue($schedule->due($location), $day);
        }
    }

    public function test_subscription_eligibility_applies_only_when_switched_on(): void
    {
        $location = $this->location();
        $this->assertTrue(app(BusinessTwinSchedule::class)->eligible($location));

        config()->set('services.business_twin.require_subscription', true);
        $this->assertFalse(app(BusinessTwinSchedule::class)->eligible($location));
    }

    public function test_import_size_follows_expected_new_reviews_and_the_allowance(): void
    {
        $location = $this->location();
        $service = app(ReviewIngestionService::class);
        $this->assertSame(50, $service->importCount($location));

        BusinessReviewImport::query()->create([
            'uuid' => (string) Str::uuid(), 'tenant_id' => $location->tenant_id, 'location_id' => $location->id, 'provider_import_id' => 'i1',
            'status' => 'completed', 'requested_count' => 5, 'imported_count' => 1, 'started_at' => now()->subDay(), 'completed_at' => now()->subDay(),
        ]);
        $this->assertSame(5, $service->importCount($location), 'Without a public observation the default applies.');

        foreach (range(1, 9) as $i) {
            BusinessPublicReview::query()->create(['tenant_id' => $location->tenant_id, 'location_id' => $location->id, 'review_id' => 'p'.$i, 'published_at' => now(), 'observed_at' => now()]);
        }
        $this->assertSame(11, $service->importCount($location));

        Cache::put('review-import-capacity:'.$location->id, 4, 60);
        $this->assertSame(4, $service->importCount($location));
        Cache::put('review-import-capacity:'.$location->id, 0, 60);
        $this->assertSame(0, $service->importCount($location));
    }

    public function test_a_running_import_is_adopted_and_only_its_own_status_is_read(): void
    {
        $location = $this->location();
        $this->mock(BundleSocialClient::class, function ($mock): void {
            $mock->shouldReceive('startGoogleReviewsImport')->once()->andThrow(new BundleSocialException(409));
            $mock->shouldReceive('getGoogleReviewsImportStatus')->andReturn(
                ['imports' => [['id' => 'running-1', 'status' => 'FETCHING_REVIEWS']]],
                ['imports' => [['id' => 'someone-else', 'status' => 'COMPLETED']]],
            );
        });
        $service = app(ReviewIngestionService::class);
        $import = $service->startImport($location, 5);

        $this->assertSame(['running-1', 'fetching_reviews'], [$import->provider_import_id, $import->status]);
        $this->assertSame('fetching_reviews', $service->poll($import)->status);
    }

    public function test_an_edited_review_drops_an_ai_draft_but_keeps_the_owners_words(): void
    {
        $location = $this->location();
        $service = app(ReviewIngestionService::class);
        $row = fn (string $id, string $text): array => ['externalReviewId' => $id.$location->id, 'id' => $id, 'starRating' => 'FIVE', 'comment' => $text];
        $service->applyRows($location, [$row('ai', 'Good'), $row('mine', 'Good')]);
        $find = fn (string $id): BusinessReview => BusinessReview::query()->where('external_review_id', $id.$location->id)->firstOrFail();
        $find('ai')->forceFill(['reply_status' => 'awaiting_approval', 'suggested_reply' => 'Thanks'])->save();
        $find('mine')->forceFill(['reply_status' => 'approved', 'suggested_reply' => 'My words', 'approved_reply' => 'My words', 'evidence' => ['owner_edited' => true]])->save();

        $service->applyRows($location, [$row('ai', 'Bad now'), $row('mine', 'Bad now')]);

        $this->assertSame(['unanswered', null], [$find('ai')->reply_status, $find('ai')->suggested_reply]);
        $this->assertSame(['awaiting_approval', 'My words', null], [$find('mine')->reply_status, $find('mine')->suggested_reply, $find('mine')->approved_reply]);
    }

    public function test_connected_review_content_not_read_for_thirty_days_is_removed(): void
    {
        $location = $this->location();
        $make = fn (string $id, int $age): BusinessReview => BusinessReview::query()->create([
            'uuid' => (string) Str::uuid(), 'tenant_id' => $location->tenant_id, 'location_id' => $location->id, 'provider' => 'bundle_social',
            'external_review_id' => $id.$location->id, 'provider_review_id' => $id, 'content_hash' => $id, 'last_synced_at' => now()->subDays($age),
        ]);
        $make('old', 31);
        $make('current', 1);

        app(ProfileRetentionService::class)->purgeExpired();

        $this->assertSame(['current'.$location->id], $location->businessReviews()->withTrashed()->pluck('external_review_id')->all());
    }

    public function test_health_details_make_a_review_sensitive(): void
    {
        $guard = app(SensitiveReviewGuard::class);

        foreach (['My root canal got an infection.', 'I am HIV positive.', 'Sunt pacient si am o infecție.'] as $text) {
            $this->assertSame('manual', $guard->classify($text)['level'], $text);
        }
        $this->assertSame('routine', $guard->classify('Friendly team and a clean clinic.')['level']);
    }
}
