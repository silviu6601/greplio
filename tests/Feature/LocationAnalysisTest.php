<?php

namespace Tests\Feature;

use App\Constants\LocationAccessLevel;
use App\Http\Controllers\Auth\RegisterController;
use App\Jobs\BuildProspectReportJob;
use App\Jobs\GenerateGrowthReportJob;
use App\Jobs\PrepareConnectedLocation;
use App\Livewire\LocationAnalysisStatus;
use App\Models\BusinessFact;
use App\Models\Location;
use App\Models\ProfileSnapshot;
use App\Models\ProspectReport;
use App\Models\ProspectSearch;
use App\Models\Tenant;
use App\Models\User;
use App\Services\BusinessManager\BusinessContextService;
use App\Services\ContinuousIntelligence\ContinuousIntelligenceService;
use App\Services\GoogleBusiness\GoogleBusinessConnectionService;
use App\Services\GrowthReport\GrowthReportStore;
use App\Services\LocationAccessService;
use App\Services\LocationAnalysisService;
use App\Services\ProfileOptimization\GoogleProfileReadService;
use App\Services\Prospects\IntelligenceVersions;
use App\Services\Prospects\ProspectReportAccessService;
use App\Services\Prospects\ProspectSettingsService;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redirect;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Mockery\MockInterface;

/** From a connected Google profile to its first analysis, without searching for the business again. */
class LocationAnalysisTest extends FeatureTest
{
    private Tenant $tenant;

    private User $user;

    private Location $location;

    /** Tests share one database, so each needs its own listing. */
    private string $placeId;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('growth_reports');
        Queue::fake();
        config(['services.dataforseo.spending_paused' => false, 'continuous_intelligence.ai_enabled' => false]);

        $this->tenant = $this->createTenant();
        $this->user = $this->createUser($this->tenant);
        $this->giveTenantRole($this->tenant, $this->user, 'admin');
        $this->location = Location::factory()->create(['tenant_id' => $this->tenant->id, 'name' => 'Loop Plumbing']);
        $this->placeId = 'place-'.Str::random(12);
        $this->actingAs($this->user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($this->tenant);
    }

    private function importProfile(): void
    {
        ProfileSnapshot::query()->create([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $this->tenant->id,
            'location_id' => $this->location->id,
            'provider' => 'bundle_social',
            'status' => 'completed',
            'identity_match_status' => 'matched',
            'normalized' => ['business_name' => 'Loop Plumbing', 'metadata' => ['placeId' => $this->placeId],
                'primary_category' => ['displayName' => 'Plumber'],
                'address' => ['addressLines' => ['1 Main St'], 'locality' => 'Chicago', 'postalCode' => '60601']],
            'capability_matrix' => [],
            'content_hash' => hash('sha256', $this->placeId),
            'captured_at' => now(),
            'expires_at' => now()->addDay(),
        ]);
    }

    private function finishedReport(): ProspectReport
    {
        $search = ProspectSearch::query()->create(['uuid' => (string) Str::uuid(), 'status' => 'completed', 'expires_at' => now()->addHour()]);

        return $search->reports()->create(['uuid' => (string) Str::uuid(), 'listing_key' => 'public-loop', 'place_id' => $this->placeId,
            'business_name' => 'Loop Plumbing', 'status' => 'completed', 'analysis_status' => 'completed_with_ai',
            'public_token_hash' => hash('sha256', Str::random(64)), 'expires_at' => now()->addWeek(), 'observed_at' => now()]);
    }

    private function reports(): Builder
    {
        return ProspectReport::query()->where('place_id', $this->placeId);
    }

    private function analysis(): LocationAnalysisService
    {
        return app(LocationAnalysisService::class);
    }

    public function test_connecting_a_business_queues_the_profile_import_for_the_person_who_connected(): void
    {
        app(GoogleBusinessConnectionService::class)->assignChannel($this->location,
            ['id' => 'channel-loop', 'name' => 'Loop Plumbing', 'address' => null, 'avatar_url' => null]);

        Queue::assertPushed(PrepareConnectedLocation::class,
            fn (PrepareConnectedLocation $job): bool => $job->locationId === $this->location->id && $job->userId === $this->user->id);
    }

    public function test_a_connected_business_starts_its_first_analysis_without_a_click(): void
    {
        $this->importProfile();
        $this->location->forceFill(['google_connection_status' => 'connected', 'google_location_id' => 'accounts/1/locations/42'])->save();

        Livewire::test(LocationAnalysisStatus::class, ['locationId' => $this->location->id])
            ->assertSee('Local search research is starting')
            ->assertDontSee('Start research');

        Queue::assertPushed(BuildProspectReportJob::class, 1);

        // Opening the page again while the first analysis is running never queues it twice.
        Livewire::test(LocationAnalysisStatus::class, ['locationId' => $this->location->id])
            ->assertSee('Local search research is starting');

        Queue::assertPushed(BuildProspectReportJob::class, 1);
    }

    public function test_a_new_analysis_is_queued_once_from_the_google_identity(): void
    {
        $this->importProfile();

        $this->assertSame(LocationAnalysisService::PREPARING, $this->analysis()->start($this->location, $this->user));
        $this->assertSame(LocationAnalysisService::PREPARING, $this->analysis()->start($this->location, $this->user));

        Queue::assertPushed(BuildProspectReportJob::class, 1);
        $report = $this->reports()->sole();
        $this->assertSame('Loop Plumbing', $report->business_name);
        $this->assertSame('Chicago', data_get($report->search->candidates, '0.search_context.city'));
        $this->assertSame(LocationAnalysisService::PREPARING, $this->analysis()->state($this->location));
    }

    public function test_a_finished_analysis_of_the_same_listing_is_reused_and_linked_without_buying(): void
    {
        $this->importProfile();
        $report = $this->finishedReport();
        app(GrowthReportStore::class)->put($report, 'snapshot.json', ['business' => ['place_id' => $this->placeId]]);

        $this->analysis()->start($this->location, $this->user);

        Queue::assertNotPushed(BuildProspectReportJob::class);
        $this->assertSame($report->id, app(ContinuousIntelligenceService::class)->sourceReport($this->location)?->id);
        $this->assertSame(1, $this->reports()->count());
    }

    public function test_paused_collection_starts_nothing_and_says_so(): void
    {
        $this->importProfile();
        config(['services.dataforseo.spending_paused' => true]);

        $this->assertSame(LocationAnalysisService::PAUSED, $this->analysis()->start($this->location, $this->user));

        Queue::assertNotPushed(BuildProspectReportJob::class);
        $this->assertSame(0, $this->reports()->count());
        Livewire::test(LocationAnalysisStatus::class, ['locationId' => $this->location->id])
            ->assertSee('New analyses are paused')->assertSee('Try again');
    }

    public function test_a_failed_analysis_can_be_retried(): void
    {
        $this->importProfile();
        $this->analysis()->start($this->location, $this->user);
        $this->reports()->sole()->forceFill(['status' => 'failed'])->save();

        $this->assertSame(LocationAnalysisService::FAILED, $this->analysis()->state($this->location));
        Livewire::test(LocationAnalysisStatus::class, ['locationId' => $this->location->id])
            ->assertSee('The analysis did not finish')->call('start')->assertSee('Local search research is starting');
        Queue::assertPushed(BuildProspectReportJob::class, 2);
    }

    public function test_an_unreadable_profile_asks_to_try_again(): void
    {
        $this->mock(GoogleProfileReadService::class, fn (MockInterface $mock) => $mock->shouldReceive('refresh')->never());

        $this->assertSame(LocationAnalysisService::NEEDS_PROFILE, $this->analysis()->state($this->location));
        Livewire::test(LocationAnalysisStatus::class, ['locationId' => $this->location->id])->assertSee('I need your Google profile first');
    }

    public function test_viewers_cannot_start_and_other_workspaces_cannot_look(): void
    {
        $this->importProfile();
        $this->withExceptionHandling();
        $viewer = $this->createUser($this->tenant);
        app(LocationAccessService::class)->assign($viewer, $this->location, LocationAccessLevel::VIEWER);
        $this->actingAs($viewer);

        Livewire::test(LocationAnalysisStatus::class, ['locationId' => $this->location->id])
            ->assertDontSee('Start research')->call('start')->assertForbidden();

        $other = Location::factory()->create(['tenant_id' => $this->createTenant()->id]);
        Livewire::test(LocationAnalysisStatus::class, ['locationId' => $other->id])->assertStatus(404);
        Queue::assertNotPushed(BuildProspectReportJob::class);
    }

    public function test_a_new_customer_lands_in_the_dashboard_after_registering(): void
    {
        $this->assertSame(url('/dashboard'), app(RegisterController::class)->redirectPath());
    }

    public function test_the_home_page_remembered_by_the_form_is_not_a_destination(): void
    {
        Redirect::setIntendedUrl(url('/'));

        $this->assertSame(url('/dashboard'), app(RegisterController::class)->redirectPath());
    }

    public function test_a_saved_report_of_the_same_name_is_not_linked_without_the_owner(): void
    {
        $report = $this->finishedReport();
        app(GrowthReportStore::class)->put($report, 'snapshot.json', ['business' => ['place_id' => $this->placeId]]);
        app(ProspectReportAccessService::class)->claim($this->user, $report->uuid);
        $this->location->forceFill(['google_connection_status' => 'not_connected'])->save();

        $this->assertSame(LocationAnalysisService::NEEDS_PROFILE, $this->analysis()->start($this->location, $this->user));
        $this->assertNull(app(ContinuousIntelligenceService::class)->sourceReport($this->location));
    }

    public function test_two_workspaces_share_one_running_analysis(): void
    {
        $this->importProfile();
        $this->analysis()->start($this->location, $this->user);
        $first = $this->location;
        $this->location = Location::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->importProfile();

        $this->assertSame(LocationAnalysisService::PREPARING, $this->analysis()->start($this->location, $this->user));

        $this->assertNotSame($first->id, $this->location->id);
        $this->assertSame(1, $this->reports()->count());
        Queue::assertPushed(BuildProspectReportJob::class, 1);
    }

    public function test_a_report_that_only_lost_its_page_is_rebuilt_not_bought_again(): void
    {
        config(['growth_report.enabled' => true]);
        $this->importProfile();
        $report = $this->finishedReport();
        $report->forceFill(['analysis_status' => 'deterministic'])->save();
        app(BusinessContextService::class)->putFact($this->location, LocationAnalysisService::FACT, ['report_id' => $report->id, 'user_id' => $this->user->id],
            'intelligence', BusinessFact::VERIFIED_PROVIDER, 'test', 'test', now());
        app(GrowthReportStore::class)->mark($report, 'failed');
        $this->assertSame(LocationAnalysisService::FAILED, $this->analysis()->state($this->location));

        $this->assertSame(LocationAnalysisService::PREPARING, $this->analysis()->start($this->location, $this->user));

        $this->assertSame(LocationAnalysisService::PREPARING, $this->analysis()->state($this->location));
        $this->assertSame(1, $this->reports()->count());
        Queue::assertPushed(GenerateGrowthReportJob::class, 1);
        Queue::assertNotPushed(BuildProspectReportJob::class);
    }

    public function test_paused_collection_does_not_queue_a_page_build_either(): void
    {
        config(['growth_report.enabled' => true, 'services.dataforseo.spending_paused' => true]);
        $this->importProfile();
        $this->finishedReport();

        $this->assertSame(LocationAnalysisService::PAUSED, $this->analysis()->start($this->location, $this->user));

        Queue::assertNotPushed(GenerateGrowthReportJob::class);
    }

    public function test_outdated_ai_wording_is_rewritten_rather_than_linked(): void
    {
        $this->importProfile();
        $old = $this->finishedReport();
        app(GrowthReportStore::class)->put($old, 'snapshot.json', ['business' => ['place_id' => $this->placeId]]);
        $this->mock(IntelligenceVersions::class)->shouldReceive('outdatedStages')->andReturn(['prioritization']);
        $this->mock(ProspectSettingsService::class, function ($settings): void {
            $settings->shouldReceive('aiEnabled')->andReturn(true);
            $settings->shouldReceive('paused')->andReturn(false);
            $settings->shouldReceive('reportTtlDays')->andReturn(30);
        });

        $this->assertSame(LocationAnalysisService::PREPARING, $this->analysis()->start($this->location, $this->user));

        $this->assertNull(app(ContinuousIntelligenceService::class)->sourceReport($this->location));
        Queue::assertPushed(BuildProspectReportJob::class, 1);
    }

    public function test_a_background_completion_never_starts_a_new_analysis(): void
    {
        $this->importProfile();
        $this->analysis()->start($this->location, $this->user);
        $report = $this->reports()->firstOrFail();
        $report->forceFill(['status' => 'revoked', 'revoked_at' => now()])->save();

        $this->analysis()->reportReady($report);

        $this->assertSame(1, $this->reports()->count());
        Queue::assertPushed(BuildProspectReportJob::class, 1);
    }
}
