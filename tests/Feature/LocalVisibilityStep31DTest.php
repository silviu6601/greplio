<?php

namespace Tests\Feature;

use App\Constants\GoogleProfileHealthIssueStatus;
use App\Constants\GreplioLocalVisibilityCapability;
use App\Constants\GreplioLocalVisibilityCustomerStatus;
use App\Constants\GreplioLocalVisibilityDecision;
use App\Constants\GreplioLocalVisibilityLifecycle;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\LocalVisibility;
use App\Jobs\Greplio\EvaluateLocalVisibilityActionJob;
use App\Models\BusinessProfileSnapshot;
use App\Models\GoogleProfileHealthIssue;
use App\Models\LocalVisibilityActionDecision;
use App\Models\Location;
use App\Models\LocationSeoSuggestion;
use App\Models\LocationVisibilityResult;
use App\Models\LocationVisibilitySnapshot;
use App\Models\LocationVisibilityTerm;
use App\Models\ReviewRequestCampaign;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\Ai\GreplioAiException;
use App\Services\Greplio\Ai\GreplioAiResult;
use App\Services\Greplio\Ai\GreplioAiRouter;
use App\Services\Greplio\LocalVisibility\LocalVisibilityActionResultVerificationService;
use App\Services\Greplio\LocalVisibility\LocalVisibilityCustomerDecisionService;
use App\Services\Greplio\LocalVisibility\LocalVisibilityPortfolioService;
use Filament\Facades\Filament;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

/**
 * Step 31D — productionized action manager + closed verification loop.
 */
class LocalVisibilityStep31DTest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Http::fake();
    }

    public function test_the_pipeline_job_is_unique_per_location_and_self_expiring(): void
    {
        $job = new EvaluateLocalVisibilityActionJob(7, 11);

        $this->assertInstanceOf(ShouldBeUnique::class, $job);
        $this->assertSame($job->uniqueId(), (new EvaluateLocalVisibilityActionJob(7, 11))->uniqueId());
        $this->assertNotSame($job->uniqueId(), (new EvaluateLocalVisibilityActionJob(7, 12))->uniqueId());
        /* A killed worker must not hold the lock (and its paid calls) forever. */
        $this->assertGreaterThan($job->timeout, $job->uniqueFor);
    }

    public function test_the_customer_page_renders_the_persisted_decision_without_ai(): void
    {
        [$tenant, $user] = $this->actor();
        $location = $this->location($tenant, 'La Umbreluțe', 'Iași', 47.1585, 27.6014);
        $this->profile($location, 'bar', 'Strada Palas 7, 700032 Iași', rating: 3.8, reviews: 41);
        $this->measuredProblem($location, competitorRating: 4.9, competitorReviews: 63);
        $campaign = $this->preparedReviewCampaign($location);

        $this->mockRouter($this->decisionPayload(
            GreplioLocalVisibilityDecision::START_REVIEW_GROWTH,
            'REVIEW_REQUEST',
            GreplioLocalVisibilityCapability::NEEDS_CUSTOMER,
            'review_requests',
            'Approve and send the prepared review request campaign',
        ));

        $summary = app(LocalVisibilityCustomerDecisionService::class)->refresh($location, ['refresh_intelligence' => false]);

        $this->assertSame(GreplioLocalVisibilityCustomerStatus::ACTION_READY, $summary['customer_status']);
        $this->assertSame('review_request_campaign', $summary['target_type']);
        $this->assertSame((string) $campaign->id, (string) $summary['target_id']);

        /* Rendering now costs nothing: no AI, no provider. */
        $this->mock(GreplioAiRouter::class, function ($mock): void {
            $mock->shouldReceive('run')->never();
        });

        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        Livewire::test(LocalVisibility::class)
            ->assertOk()
            ->assertSee('Approve and send the prepared review request campaign');

        $modal = Livewire::test(LocalVisibility::class)
            ->mountAction('reviewLocation', ['locationId' => $location->id]);

        $html = $modal->getMountedActionModalHtml();

        $this->assertStringContainsString('Approve and send the prepared review request campaign', $html);
        $this->assertStringContainsString('Greplio will continue measuring visibility after this.', $html);
        $this->assertStringContainsString('/review-request-campaigns/'.$campaign->id.'/edit', html_entity_decode($html));
    }

    public function test_an_unchanged_fingerprint_does_not_regenerate_the_decision(): void
    {
        [$tenant] = $this->actor();
        $location = $this->supportedProfileLocation($tenant);
        $this->mockRouter($this->decisionPayload(
            GreplioLocalVisibilityDecision::FIX_PROFILE,
            'PROFILE_HEALTH',
            GreplioLocalVisibilityCapability::NEEDS_CUSTOMER,
            (string) $this->openIssue($location)->id,
            'Add a phone number',
        ));

        $service = app(LocalVisibilityCustomerDecisionService::class);
        $first = $service->refresh($location, ['refresh_intelligence' => false]);
        $second = $service->refresh($location, ['refresh_intelligence' => false]);

        $this->assertSame(1, $first['ai_calls']);
        $this->assertSame(0, $second['ai_calls']);
        $this->assertSame($first['context_fingerprint'], $second['context_fingerprint']);
    }

    public function test_a_changed_context_recomputes_the_decision(): void
    {
        [$tenant] = $this->actor();
        $location = $this->supportedProfileLocation($tenant);
        $issue = $this->openIssue($location);
        $this->mockRouter($this->decisionPayload(
            GreplioLocalVisibilityDecision::FIX_PROFILE,
            'PROFILE_HEALTH',
            GreplioLocalVisibilityCapability::NEEDS_CUSTOMER,
            (string) $issue->id,
            'Add a phone number',
        ));

        $service = app(LocalVisibilityCustomerDecisionService::class);
        $first = $service->refresh($location, ['refresh_intelligence' => false]);

        /* A new eligible search changes the fingerprint. */
        $term = $this->term($location, 'rooftop bar iasi', LocationVisibilityTerm::SOURCE_GREPLIO_ADDITIONAL_CATEGORY);
        $this->snapshot($location, $term, 3);

        $this->mockRouter($this->decisionPayload(
            GreplioLocalVisibilityDecision::FIX_PROFILE,
            'PROFILE_HEALTH',
            GreplioLocalVisibilityCapability::NEEDS_CUSTOMER,
            (string) $issue->id,
            'Add a phone number',
        ));

        $second = $service->refresh($location, ['refresh_intelligence' => false]);

        $this->assertNotSame($first['context_fingerprint'], $second['context_fingerprint']);
        $this->assertSame(1, $second['ai_calls']);
    }

    public function test_a_stale_or_foreign_target_suppresses_the_cta(): void
    {
        [$tenant] = $this->actor();
        $location = $this->location($tenant, 'La Umbreluțe', 'Iași', 47.1585, 27.6014);
        $this->profile($location, 'bar', 'Strada Palas 7, 700032 Iași', rating: 3.8, reviews: 41);
        $this->measuredProblem($location, competitorRating: 4.9, competitorReviews: 63);

        $completed = ReviewRequestCampaign::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'name' => 'Already sent',
            'channel' => 'email',
            'status' => 'completed',
            'sent_count' => 4,
        ]);

        $this->mockRouter($this->decisionPayload(
            GreplioLocalVisibilityDecision::START_REVIEW_GROWTH,
            'REVIEW_REQUEST',
            GreplioLocalVisibilityCapability::NEEDS_CUSTOMER,
            'review_requests',
            'Approve and send the prepared review request campaign',
        ));

        $summary = app(LocalVisibilityCustomerDecisionService::class)->refresh($location, ['refresh_intelligence' => false]);

        /* The only draft-free state cannot be the customer action. */
        $this->assertNull($summary['authorized_action_type']);
        $this->assertNull($summary['cta_url']);
        $this->assertSame(GreplioLocalVisibilityCustomerStatus::MONITORING, $summary['customer_status']);
        $this->assertNotNull($completed->id);
    }

    public function test_a_foreign_tenant_target_is_rejected(): void
    {
        [$tenant] = $this->actor();
        $location = $this->supportedProfileLocation($tenant);

        $otherTenant = $this->createTenant();
        $foreign = GoogleProfileHealthIssue::query()->create([
            'tenant_id' => $otherTenant->id,
            'location_id' => $this->location($otherTenant, 'Foreign', 'Iași', 47.1585, 27.6014)->id,
            'issue_key' => 'missing_phone',
            'issue_role' => GoogleProfileHealthIssue::ROLE_NEXT,
            'priority' => 'improve',
            'title' => 'Add a phone number',
            'why_it_matters' => 'Foreign issue.',
            'how_to_fix_summary' => 'Add it.',
            'action_capability' => 'OPEN_GOOGLE',
            'action_type' => 'fix_in_google',
            'status' => GoogleProfileHealthIssueStatus::NEEDS_ACTION,
            'verification' => ['exists' => true, 'result' => 'still_present', 'source' => 'verified_profile.phone'],
            'first_detected_at' => now(),
            'last_detected_at' => now(),
            'last_verified_at' => now(),
        ]);

        $this->mockRouter($this->decisionPayload(
            GreplioLocalVisibilityDecision::FIX_PROFILE,
            'PROFILE_HEALTH',
            GreplioLocalVisibilityCapability::NEEDS_CUSTOMER,
            (string) $foreign->id,
            'Add a phone number',
        ));

        $summary = app(LocalVisibilityCustomerDecisionService::class)->refresh($location, ['refresh_intelligence' => false]);

        $this->assertNull($summary['authorized_action_type']);
        $this->assertNull($summary['cta_url']);
    }

    public function test_a_prepared_google_post_is_never_productionized(): void
    {
        [$tenant] = $this->actor();
        $location = $this->location($tenant, 'Rooftop Bars NYC', 'New York', 40.7128, -74.0060);
        $this->profile($location, 'bar', '1 Main St, New York');
        $this->measuredProblem($location);

        $postIssue = GoogleProfileHealthIssue::query()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'issue_key' => 'publish_google_post',
            'issue_role' => GoogleProfileHealthIssue::ROLE_NEXT,
            'priority' => 'improve',
            'title' => 'Share a current Google Post',
            'why_it_matters' => 'Profile freshness.',
            'how_to_fix_summary' => 'Publish a post.',
            'action_capability' => 'GREPLIO_CAN_DO',
            'action_type' => 'create_google_post',
            'status' => GoogleProfileHealthIssueStatus::NEEDS_ACTION,
            'verification' => ['exists' => true, 'result' => 'still_present', 'source' => 'greplio_observed.latest_observed_post_at'],
            'first_detected_at' => now(),
            'last_detected_at' => now(),
            'last_verified_at' => now(),
        ]);

        $this->preparedGooglePost($location);

        $this->mockRouter($this->decisionPayload(
            GreplioLocalVisibilityDecision::FIX_PROFILE,
            'PROFILE_HEALTH',
            GreplioLocalVisibilityCapability::NEEDS_CUSTOMER,
            (string) $postIssue->id,
            'Publish the prepared Google Post',
        ));

        $summary = app(LocalVisibilityCustomerDecisionService::class)->refresh($location, ['refresh_intelligence' => false]);

        $this->assertNull($summary['authorized_action_type']);
        $this->assertSame(GreplioLocalVisibilityCustomerStatus::MONITORING, $summary['customer_status']);
        $this->assertSame('Nothing to change right now', $summary['customer_title']);
    }

    public function test_a_supported_profile_action_survives_concurrent_maintenance(): void
    {
        [$tenant] = $this->actor();
        $location = $this->supportedProfileLocation($tenant);
        $issue = $this->openIssue($location);
        $this->mockRouter($this->decisionPayload(
            GreplioLocalVisibilityDecision::FIX_PROFILE,
            'PROFILE_HEALTH',
            GreplioLocalVisibilityCapability::NEEDS_CUSTOMER,
            (string) $issue->id,
            'Add a phone number',
        ));

        $summary = app(LocalVisibilityCustomerDecisionService::class)->refresh($location, ['refresh_intelligence' => false]);
        $row = app(LocalVisibilityPortfolioService::class)->row($location, $tenant);

        $this->assertSame(GreplioLocalVisibilityCustomerStatus::ACTION_READY, $summary['customer_status']);
        $this->assertSame('profile_health_issue', $summary['target_type']);
        $this->assertNotNull($summary['cta_url']);
        $this->assertNotNull($row['secondary_greplio_status']);
        $this->assertSame('Add a phone number', $row['primary_customer_message']);
    }

    public function test_no_action_renders_monitoring_copy_without_a_cta(): void
    {
        [$tenant, $user] = $this->actor();
        $location = $this->location($tenant, 'Berăria Veche', 'Iași', 47.1814853, 27.5722627);
        $this->profile($location, 'restaurant', 'Strada Sărărie 212, 700452 Iași', rating: 4.4, reviews: 420);
        $this->measuredProblem($location, competitorRating: 4.3, competitorReviews: 300, category: 'restaurant');
        $this->mockRouter($this->decisionPayload(
            GreplioLocalVisibilityDecision::NO_ACTION_MONITOR,
            'NONE',
            GreplioLocalVisibilityCapability::NO_ACTION,
            null,
            'Nothing to change right now',
        ));

        $summary = app(LocalVisibilityCustomerDecisionService::class)->refresh($location, ['refresh_intelligence' => false]);

        $this->assertSame(GreplioLocalVisibilityCustomerStatus::MONITORING, $summary['customer_status']);
        $this->assertNull($summary['cta_url']);
        $this->assertSame('Nothing to change right now', $summary['customer_title']);

        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        $html = Livewire::test(LocalVisibility::class)
            ->mountAction('reviewLocation', ['locationId' => $location->id])
            ->getMountedActionModalHtml();

        $this->assertStringContainsString('Nothing to change right now', $html);
        $this->assertStringContainsString('Greplio is continuing to monitor this location.', $html);
    }

    public function test_verification_starts_only_after_deterministic_proof_of_completion(): void
    {
        [$tenant] = $this->actor();
        $location = $this->location($tenant, 'La Umbreluțe', 'Iași', 47.1585, 27.6014);
        $this->profile($location, 'bar', 'Strada Palas 7, 700032 Iași', rating: 3.8, reviews: 41);
        $this->measuredProblem($location, competitorRating: 4.9, competitorReviews: 63);
        $campaign = $this->preparedReviewCampaign($location);
        $this->mockRouter($this->decisionPayload(
            GreplioLocalVisibilityDecision::START_REVIEW_GROWTH,
            'REVIEW_REQUEST',
            GreplioLocalVisibilityCapability::NEEDS_CUSTOMER,
            'review_requests',
            'Approve and send the prepared review request campaign',
        ));

        $verification = app(LocalVisibilityActionResultVerificationService::class);
        app(LocalVisibilityCustomerDecisionService::class)->refresh($location, ['refresh_intelligence' => false]);

        /* Nothing sent yet → no completion, no verification start. */
        $pending = $verification->refresh($location);
        $this->assertSame('awaiting_action_completion', $pending['status']);
        $this->assertNull(LocalVisibilityActionDecision::query()->where('location_id', $location->id)->first()?->verification_started_at);

        /* Deterministic proof: the campaign was genuinely sent. */
        $campaign->forceFill(['status' => 'sending', 'sent_count' => 2])->save();
        $completed = $verification->refresh($location);
        $this->assertSame('completion_recorded', $completed['status']);

        $row = LocalVisibilityActionDecision::query()->where('location_id', $location->id)->first();
        $this->assertNotNull($row?->action_completed_at);
        $this->assertNotNull($row?->verification_started_at);
        $this->assertSame(GreplioLocalVisibilityLifecycle::CHECKING_RESULTS, $row?->lifecycle_state);
    }

    public function test_verification_compares_only_eligible_measurements_and_never_claims_causation(): void
    {
        [$tenant] = $this->actor();
        $location = $this->location($tenant, 'La Umbreluțe', 'Iași', 47.1585, 27.6014);
        $this->profile($location, 'bar', 'Strada Palas 7, 700032 Iași', rating: 3.8, reviews: 41);
        [$strong, $weak] = $this->measuredProblem($location, competitorRating: 4.9, competitorReviews: 63);
        $campaign = $this->preparedReviewCampaign($location);
        $this->mockRouter($this->decisionPayload(
            GreplioLocalVisibilityDecision::START_REVIEW_GROWTH,
            'REVIEW_REQUEST',
            GreplioLocalVisibilityCapability::NEEDS_CUSTOMER,
            'review_requests',
            'Approve and send the prepared review request campaign',
        ));

        app(LocalVisibilityCustomerDecisionService::class)->refresh($location, ['refresh_intelligence' => false]);

        /* A malformed search appears afterwards and must stay out of the baseline. */
        $malformed = $this->term($location, 'bar bar iasi', LocationVisibilityTerm::SOURCE_LOCATION_NAME);
        $this->snapshot($location, $malformed, 1);

        $campaign->forceFill(['status' => 'sending', 'sent_count' => 3])->save();

        $verification = app(LocalVisibilityActionResultVerificationService::class);
        $verification->refresh($location);

        /* Two cycles of eligible measurements, clearly improved. */
        foreach ([1, 1, 1, 1] as $position) {
            $this->snapshot($location, $strong, $position);
            $this->snapshot($location, $weak, $position + 1);
        }

        $result = $verification->refresh($location)['result'] ?? null;

        $this->assertNotNull($result);
        $this->assertSame(LocalVisibilityActionResultVerificationService::RESULT_IMPROVED, $result['state']);
        $this->assertStringContainsString('after this action', (string) $result['message']);
        $this->assertStringNotContainsString('caused', (string) $result['message']);
        $this->assertStringNotContainsString('bar bar iasi', (string) json_encode($result['baseline']));

        /* The drawer surfaces it as a small, plain-language section. */
        $this->actingAs($this->actorUser($tenant));
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        $html = Livewire::test(LocalVisibility::class)
            ->mountAction('reviewLocation', ['locationId' => $location->id])
            ->getMountedActionModalHtml();

        $this->assertStringContainsString('Since the last action', $html);
        $this->assertStringContainsString('Visibility improved after this action', $html);
    }

    public function test_a_provider_failure_never_fabricates_a_customer_action(): void
    {
        [$tenant] = $this->actor();
        $location = $this->supportedProfileLocation($tenant);

        $this->mock(GreplioAiRouter::class, function ($mock): void {
            $mock->shouldReceive('run')->andThrow(GreplioAiException::unsupportedTask('failure'));
        });

        $summary = app(LocalVisibilityCustomerDecisionService::class)->refresh($location, ['refresh_intelligence' => false]);

        $this->assertNull($summary['authorized_action_type']);
        $this->assertNull($summary['cta_url']);
        $this->assertContains($summary['customer_status'], [
            GreplioLocalVisibilityCustomerStatus::MONITORING,
            GreplioLocalVisibilityCustomerStatus::GATHERING_DATA,
        ]);
    }

    // ── helpers ──────────────────────────────────────────────

    /**
     * @return array{0: Tenant, 1: User}
     */
    private function actor(): array
    {
        $tenant = $this->createTenant();

        return [$tenant, $this->actorUser($tenant)];
    }

    private function actorUser(Tenant $tenant): User
    {
        return $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
        ]);
    }

    private function location(Tenant $tenant, string $name, string $city, float $latitude, float $longitude): Location
    {
        return Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => $name,
            'city' => $city,
            'state' => 'IS',
            'country' => 'RO',
            'latitude' => $latitude,
            'longitude' => $longitude,
        ]);
    }

    private function profile(Location $location, string $category, string $address, float $rating = 4.6, int $reviews = 120): BusinessProfileSnapshot
    {
        return BusinessProfileSnapshot::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'business_name' => (string) $location->name,
            'primary_category' => $category,
            'address' => $address,
            'phone' => '+40 232 000 000',
            'rating' => $rating,
            'review_count' => $reviews,
            'is_claimed' => true,
            'synced_at' => now(),
        ]);
    }

    /**
     * @return array<int, LocationVisibilityTerm>
     */
    private function measuredProblem(Location $location, float $competitorRating = 4.6, int $competitorReviews = 150, string $category = 'bar'): array
    {
        $city = strtolower((string) $location->city);
        $strong = $this->term($location, 'rooftop '.$category.' '.$city, LocationVisibilityTerm::SOURCE_GREPLIO_PRIMARY_CATEGORY);
        $weak = $this->term($location, $category.' '.$city, LocationVisibilityTerm::SOURCE_GREPLIO_ADDITIONAL_CATEGORY);

        foreach ([1, 2, 1] as $position) {
            $this->snapshot($location, $strong, $position);
        }

        foreach ([18, 22, 20] as $position) {
            $this->snapshot($location, $weak, $position);
        }

        for ($index = 0; $index < 6; $index++) {
            $this->observedResult($this->snapshot($location, $weak, 22), 1, 'Recurring Rival', $competitorRating, $competitorReviews);
        }

        return [$strong, $weak];
    }

    private function supportedProfileLocation(Tenant $tenant): Location
    {
        $location = $this->location($tenant, 'Rooftop Bars NYC', 'New York', 40.7128, -74.0060);
        $this->profile($location, 'bar', '1 Main St, New York');
        $this->measuredProblem($location);

        return $location;
    }

    private function openIssue(Location $location): GoogleProfileHealthIssue
    {
        return GoogleProfileHealthIssue::query()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'issue_key' => 'missing_phone',
            'issue_role' => GoogleProfileHealthIssue::ROLE_NEXT,
            'priority' => 'improve',
            'title' => 'Add a phone number',
            'why_it_matters' => 'Customers cannot call the business.',
            'how_to_fix_summary' => 'Add the number.',
            'action_capability' => 'OPEN_GOOGLE',
            'action_type' => 'fix_in_google',
            'status' => GoogleProfileHealthIssueStatus::NEEDS_ACTION,
            'fact_basis' => 'verified_profile.phone',
            'verification' => ['trust' => 'high', 'exists' => true, 'result' => 'still_present', 'source' => 'verified_profile.phone'],
            'first_detected_at' => now()->subDays(2),
            'last_detected_at' => now(),
            'last_verified_at' => now(),
        ]);
    }

    private function preparedGooglePost(Location $location): LocationSeoSuggestion
    {
        return LocationSeoSuggestion::query()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'suggestion_type' => 'google_post',
            'status' => 'suggested',
            'priority' => 'medium',
            'publish_status' => 'draft',
            'title' => 'Share a service-and-atmosphere focused update',
            'summary' => 'Prepared post waiting for approval.',
        ]);
    }

    private function preparedReviewCampaign(Location $location): ReviewRequestCampaign
    {
        return ReviewRequestCampaign::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'name' => 'Review growth — '.$location->name,
            'channel' => 'email',
            'status' => 'draft',
            'total_recipients' => 0,
            'eligible_recipients_count' => 0,
            'sent_count' => 0,
        ]);
    }

    private function term(Location $location, string $term, string $sourceType): LocationVisibilityTerm
    {
        return LocationVisibilityTerm::query()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'term' => $term,
            'source_type' => $sourceType,
            'is_active' => true,
            'metadata' => ['provenance' => 'test fixture'],
        ]);
    }

    private function snapshot(Location $location, LocationVisibilityTerm $term, int $position): LocationVisibilitySnapshot
    {
        return LocationVisibilitySnapshot::query()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'tracked_term_id' => $term->id,
            'searched_at' => now(),
            'search_origin_latitude' => (float) $location->latitude,
            'search_origin_longitude' => (float) $location->longitude,
            'search_origin_label' => 'near_premises:location_coordinate',
            'provider' => 'dataforseo',
            'target_found' => true,
            'target_position' => $position,
            'result_count' => 10,
            'provider_cost' => 0.002,
            'status' => 'success',
        ]);
    }

    private function observedResult(LocationVisibilitySnapshot $snapshot, int $position, string $name, float $rating, int $reviews): LocationVisibilityResult
    {
        return LocationVisibilityResult::query()->create([
            'snapshot_id' => $snapshot->id,
            'position' => $position,
            'business_name' => $name,
            'rating_value' => $rating,
            'votes_count' => $reviews,
        ]);
    }

    /**
     * The router mock answers every action-manager call with the given payload.
     *
     * @param  array<string, mixed>  $payload
     */
    private function mockRouter(array $payload): void
    {
        $this->mock(GreplioAiRouter::class, function ($mock) use ($payload): void {
            $mock->shouldReceive('run')->andReturn(new GreplioAiResult(
                task: 'local_visibility_action_manager',
                provider: 'deepseek',
                model: 'deepseek-v4-pro',
                protocol: 'responses',
                content: (string) json_encode($payload),
                structured: $payload,
                requestId: 'test',
                inputTokens: 100,
                outputTokens: 50,
                reasoningTokens: 10,
                latencyMs: 1000.0,
            ));
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function decisionPayload(
        string $decision,
        string $actionType,
        string $capability,
        ?string $workflowId,
        string $title,
    ): array {
        return [
            'decision' => $decision,
            'headline' => $title,
            'plain_language_problem' => 'A measured visibility weakness exists for this location.',
            'evidence' => ['One measured search is weaker than the strongest one.'],
            'recommended_experiment' => [
                'action_type' => $actionType,
                'title' => $title,
                'why_now' => 'A verified condition supports this action.',
                'capability' => $capability,
                'destination' => $actionType,
                'preparation_allowed' => false,
                'existing_workflow_id' => $workflowId,
            ],
            'greplio_doing_now' => [],
            'needs_customer' => $capability === GreplioLocalVisibilityCapability::NEEDS_CUSTOMER,
            'verification_plan' => [
                'recheck_after_cycles' => 2,
                'what_will_be_compared' => 'the same eligible searches after the action',
                'baseline_summary' => 'the current eligible measured positions',
            ],
            'confidence_state' => 'ENOUGH_EVIDENCE',
        ];
    }
}
