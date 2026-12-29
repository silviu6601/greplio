<?php

namespace Tests\Feature;

use App\Constants\GoogleConnectionStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\Location\BusinessTwin;
use App\Jobs\SyncBusinessTwin;
use App\Models\BusinessPublicReview;
use App\Models\BusinessReviewImport;
use App\Models\BusinessTwinRun;
use App\Models\BusinessTwinVersion;
use App\Models\Location;
use App\Models\ProfileSnapshot;
use App\Models\ProviderPurchase;
use App\Services\BusinessTwin\BusinessTwinService;
use App\Services\BusinessTwin\BusinessTwinSync;
use App\Services\ReviewManager\ReviewIngestionService;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Livewire\Livewire;

class BusinessTwinTest extends FeatureTest
{
    private array $listing = [];

    private array $reviewResult = [];

    private bool $reviewsReady = true;

    private bool $submissionLost = false;

    protected function setUp(): void
    {
        parent::setUp();

        BusinessTwinRun::query()->delete();
        Cache::flush();
        config()->set('services.dataforseo.login', 'test');
        config()->set('services.dataforseo.password', 'test');
        config()->set('services.dataforseo.base_url', 'https://seo.test');
        config()->set('services.dataforseo.spending_paused', false);
        config()->set('services.bundle_social.enabled', false);
        $this->listing = ['place_id' => 'PLACE-1', 'cid' => '42', 'title' => 'Acme Plumbing', 'phone' => '+1555', 'rating' => ['value' => 4.8, 'votes_count' => 3], 'total_photos' => 0];
        $this->reviewResult = ['place_id' => 'PLACE-1', 'reviews_count' => 3, 'items' => [$this->review('a'), $this->review('b'), $this->review('c', null)]];
        $this->fake();
    }

    private function review(string $id, ?string $text = 'Great', ?string $reply = null): array
    {
        return ['review_id' => $id, 'review_text' => $text, 'rating' => ['value' => 5], 'timestamp' => '2026-08-04 19:14:45 +00:00', 'owner_answer' => $reply];
    }

    private function fake(): void
    {
        Http::fake(function (Request $request) {
            $url = $request->url();
            $ok = fn (array $task) => Http::response(['status_code' => 20000, 'tasks' => [$task]]);

            return match (true) {
                str_contains($url, '/locations') => $ok(['status_code' => 20000, 'result' => [['location_name' => 'Austin,Texas,United States', 'location_code' => 1, 'location_type' => 'City']]]),
                str_contains($url, 'my_business_info') => $ok(['status_code' => 20000, 'cost' => 0.0054, 'id' => 'info-1', 'result' => [['datetime' => now()->toDateTimeString().' +00:00', 'items' => [$this->listing]]]]),
                str_contains($url, 'reviews/task_post') => $this->submissionLost ? Http::response('Bad gateway', 502) : $ok(['status_code' => 20100, 'cost' => 0.0075, 'id' => 'task-1']),
                str_contains($url, 'reviews/task_get') => $ok($this->reviewsReady ? ['status_code' => 20000, 'result' => [$this->reviewResult]] : ['status_code' => 40602]),
                default => Http::response([], 500),
            };
        });
    }

    private function location(): Location
    {
        $location = Location::factory()->create(['tenant_id' => $this->createTenant()->id]);
        $location->forceFill(['google_location_id' => 'g-'.$location->id, 'google_connection_status' => GoogleConnectionStatus::CONNECTED->value])->save();
        ProfileSnapshot::factory()->create([
            'location_id' => $location->id, 'provider_metadata' => ['place_id' => 'PLACE-1'],
            'normalized' => ['address' => ['locality' => 'Austin', 'administrativeArea' => 'TX', 'regionCode' => 'US']],
        ]);

        return $location;
    }

    private function sync(Location $location, string $trigger = 'onboarding'): void
    {
        app(BusinessTwinSync::class)->sync($location, $trigger);
    }

    private function collect(Location $location): BusinessTwinRun
    {
        $run = BusinessTwinRun::query()->where('location_id', $location->id)->where('operation', 'public_reviews')->latest('id')->firstOrFail();

        return app(BusinessTwinSync::class)->reconcile($run);
    }

    private function posts(string $needle): int
    {
        return Http::recorded(fn (Request $request): bool => $request->method() === 'POST' && str_contains($request->url(), $needle))->count();
    }

    public function test_onboarding_collects_the_listing_and_newest_reviews_into_one_twin(): void
    {
        $location = $this->location();
        $this->sync($location);
        $this->assertSame('completed', $this->collect($location)->status);

        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'reviews/task_post')
            && $request[0]['depth'] === 100 && $request[0]['sort_by'] === 'newest' && $request[0]['place_id'] === 'PLACE-1' && ! isset($request[0]['keyword']));
        $twin = app(BusinessTwinService::class)->json($location);
        $this->assertSame('ready', $twin['state']);
        $this->assertSame('matched', $twin['identity']['match_status']);
        $this->assertSame(3, $twin['public_reviews']['distinct_count']);
        $this->assertSame('complete', $twin['public_reviews']['coverage']);
        $this->assertSame('observed', $twin['field_provenance']['media.photo_count']['status']);
        $this->assertSame(0, $twin['public_profile']['media']['photo_count']);
        $this->assertSame('not_returned', $twin['field_provenance']['description']['status']);
        $this->assertNull($twin['public_profile']['description']);
    }

    public function test_repeating_a_sync_buys_nothing_twice_and_adds_no_version_or_review(): void
    {
        $location = $this->location();
        $this->sync($location);
        $this->collect($location);
        $this->sync($location, 'manual');

        $this->assertSame(1, $this->posts('task_post'));
        $this->assertSame(1, $this->posts('my_business_info'));
        $this->assertSame(1, BusinessTwinVersion::query()->where('location_id', $location->id)->count());
        $this->assertSame(3, BusinessPublicReview::query()->where('location_id', $location->id)->count());
    }

    public function test_changes_to_the_listing_reviews_and_replies_make_new_versions(): void
    {
        $location = $this->location();
        $this->sync($location);
        $this->collect($location);
        ProviderPurchase::query()->delete();
        $this->travel(1)->minutes();
        $this->listing['phone'] = '+1999';
        $this->reviewResult['items'] = [$this->review('a', 'Edited', 'Thank you'), $this->review('d')];
        $this->sync($location, 'manual');
        $this->assertSame('partial', $this->collect($location)->status);

        $changes = BusinessTwinVersion::query()->where('location_id', $location->id)->get()->flatMap(fn ($version) => collect($version->changes)->pluck('type'))->all();
        $this->assertEqualsCanonicalizing(['contact.phone', 'review_text_changed', 'owner_reply_new', 'new_review'], $changes);
        // Reviews that dropped out of the newest set are kept.
        $this->assertSame(4, BusinessPublicReview::query()->where('location_id', $location->id)->count());
    }

    public function test_review_counts_at_the_edges_are_reported_honestly(): void
    {
        foreach ([[0, 0, 'complete'], [1, 1, 'complete'], [99, 99, 'complete'], [100, 100, 'complete'], [250, 100, 'complete'], [250, 60, 'partial']] as [$total, $returned, $coverage]) {
            $location = $this->location();
            $result = ['reviews_count' => $total, 'items' => array_map(fn (int $i): array => $this->review('r'.$i), $returned === 0 ? [] : range(1, $returned))];
            $saved = app(BusinessTwinService::class)->recordReviews($location, $result, 100, now());
            $this->assertSame([$returned, $coverage], [$saved['distinct'], $saved['coverage']], "total {$total}");
        }
    }

    public function test_another_business_is_never_accepted(): void
    {
        $location = $this->location();
        $this->listing['place_id'] = 'SOMEONE-ELSE';
        $this->sync($location);

        $this->assertDatabaseHas('business_twin_runs', ['location_id' => $location->id, 'operation' => 'public_profile', 'status' => 'failed', 'error' => 'identity_mismatch']);
        $this->assertNull(app(BusinessTwinService::class)->latest($location)?->public_profile);
        $this->assertTrue($location->refresh()->isGoogleConnected());
    }

    public function test_pending_task_is_resumed_and_a_failed_pull_keeps_earlier_data(): void
    {
        $location = $this->location();
        $this->reviewsReady = false;
        $this->sync($location);
        $run = $this->collect($location);
        $this->assertSame('processing', $run->status);
        $this->assertNotNull($run->next_retry_at);

        $this->reviewsReady = true;
        $this->travel(5)->minutes();
        $this->artisan('business-twin:reconcile')->assertSuccessful();
        $this->assertSame('completed', $run->refresh()->status);
        $this->assertSame(1, $this->posts('task_post'));

        config()->set('services.dataforseo.spending_paused', true);
        ProviderPurchase::query()->delete();
        $this->sync($location, 'manual');
        $this->assertDatabaseHas('business_twin_runs', ['location_id' => $location->id, 'operation' => 'public_profile', 'status' => 'paused']);
        $this->assertSame('Acme Plumbing', app(BusinessTwinService::class)->json($location)['public_profile']['name']);
    }

    public function test_an_unanswered_submission_is_not_sent_again(): void
    {
        $location = $this->location();
        $this->submissionLost = true;
        $this->sync($location);
        $this->sync($location, 'manual');

        $this->assertSame(1, $this->posts('task_post'));
        $this->assertSame(['submit_unknown', 'submit_unknown'], BusinessTwinRun::query()->where('location_id', $location->id)->where('operation', 'public_reviews')->pluck('status')->all());
    }

    public function test_a_late_task_cannot_write_after_disconnect(): void
    {
        $location = $this->location();
        $this->reviewsReady = false;
        $this->sync($location);
        $location->forceFill(['google_connection_status' => GoogleConnectionStatus::NOT_CONNECTED->value])->save();
        $this->reviewsReady = true;

        $this->assertSame('cancelled', $this->collect($location)->status);
        $this->assertSame(0, BusinessPublicReview::query()->where('location_id', $location->id)->count());
    }

    public function test_the_page_is_tenant_scoped_and_hides_supplier_names_from_customers(): void
    {
        $location = $this->location();
        $this->sync($location);
        $this->collect($location);
        $user = $this->createUser($location->tenant);
        $this->giveTenantRole($location->tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($location->tenant);

        $page = Livewire::test(BusinessTwin::class, ['location' => $location->id])->assertSee($location->name);
        $page->set('tab', 'public')->assertSee('Acme Plumbing');
        foreach (array_keys(BusinessTwin::TABS) as $tab) {
            $page->set('tab', $tab)->assertOk()->assertDontSee('dataforseo')->assertDontSee('task-1');
        }

        $other = $this->location();
        $this->expectException(ModelNotFoundException::class);
        Livewire::test(BusinessTwin::class, ['location' => $other->id]);
    }

    public function test_home_reports_only_the_recorded_state_of_the_first_collection(): void
    {
        $location = $this->location();
        $location->forceFill(['google_connected_at' => now()])->save();
        $service = app(BusinessTwinService::class);

        $this->assertSame('importing', $service->progress($location)['state']);
        $this->reviewsReady = false;
        $this->sync($location);
        $this->assertSame(['completed', 'importing'], array_column($service->progress($location)['rows'], 'state'));

        $this->reviewsReady = true;
        $this->collect($location);
        $this->assertSame('ready', $service->progress($location)['state']);
        $this->assertSame(3, $service->progress($location)['rows'][1]['count']);

        $this->travel(2)->days();
        $this->assertNull($service->progress($location));
    }

    public function test_a_european_business_is_never_searched_for_in_the_united_states(): void
    {
        $location = $this->location();
        ProfileSnapshot::query()->where('location_id', $location->id)->update(['normalized' => ['address' => ['regionCode' => 'RO']]]);

        $this->sync($location);

        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'my_business_info') && $request[0]['location_name'] === 'Romania');
    }

    public function test_an_unknown_country_is_reported_and_nothing_is_bought(): void
    {
        $location = $this->location();
        ProfileSnapshot::query()->where('location_id', $location->id)->update(['normalized' => []]);

        $this->sync($location);

        $this->assertSame(['geography_unknown'], BusinessTwinRun::query()->where('source', 'dataforseo')->pluck('error')->unique()->values()->all());
        $this->assertSame(0, $this->posts('my_business_info') + $this->posts('reviews/task_post'));
    }

    public function test_a_paused_first_collection_resumes_by_itself(): void
    {
        $location = $this->location();
        config()->set('services.dataforseo.spending_paused', true);
        $this->sync($location);
        Queue::fake();

        app(BusinessTwinSync::class)->resumePaused();
        Queue::assertNothingPushed();

        config()->set('services.dataforseo.spending_paused', false);
        app(BusinessTwinSync::class)->resumePaused();
        Queue::assertPushed(SyncBusinessTwin::class, 1);
    }

    public function test_a_running_review_import_is_waited_for_instead_of_being_called_partial(): void
    {
        $location = $this->location();
        $location->forceFill(['bundle_team_id' => 'team-running-'.$location->id])->save();
        $import = BusinessReviewImport::query()->create([
            'uuid' => (string) Str::uuid(), 'tenant_id' => $location->tenant_id, 'location_id' => $location->id, 'provider_import_id' => 'imp-1', 'status' => 'processing',
        ]);
        $this->mock(ReviewIngestionService::class, function ($mock) use ($import): void {
            $mock->shouldReceive('synchronize')->andReturn($import);
            $mock->shouldReceive('poll')->andReturnUsing(function () use ($import): BusinessReviewImport {
                $import->forceFill(['status' => 'completed'])->save();

                return $import;
            });
        });

        $this->sync($location);
        $run = BusinessTwinRun::query()->where('location_id', $location->id)->where('operation', 'authorized_reviews')->sole();
        $this->assertSame('processing', $run->status);

        $this->travel(2)->minutes();
        $this->assertSame('completed', app(BusinessTwinSync::class)->reconcile($run)->status);
    }
}
