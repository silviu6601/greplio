<?php

namespace Tests\Feature;

use App\Jobs\GenerateWeeklyPostDraft;
use App\Models\BusinessAiState;
use App\Models\BusinessContentGeneration;
use App\Models\BusinessContentItem;
use App\Models\BusinessFact;
use App\Models\BusinessTwinVersion;
use App\Models\GoogleCategoryLabel;
use App\Models\GrowthOpportunity;
use App\Models\GrowthOpportunityDecision;
use App\Models\Location;
use App\Models\ProfileSnapshot;
use App\Models\Tenant;
use App\Services\AiBrain\AiBrainException;
use App\Services\ContentManager\ContentDrafter;
use App\Services\ContentManager\ContentManagerService;
use App\Services\ContentManager\ContentPolicyGuard;
use App\Services\ContentManager\ContentTopicSelector;
use App\Services\ContentManager\WeeklyPostDraftService;
use App\Services\Prospects\GrowthOpportunityEngine;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Mockery\MockInterface;

class WeeklyPostDraftTest extends FeatureTest
{
    /** @var array<int, int> */
    private array $tenants = [];

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2027-01-01 12:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        if ($this->tenants !== []) {
            Tenant::query()->whereKey($this->tenants)->delete();
        }
        parent::tearDown();
    }

    public function test_scheduler_command_and_sync_worker_create_exactly_one_private_weekly_post(): void
    {
        $location = $this->business(['Teeth Whitening']);

        $this->mock(ContentDrafter::class, fn (MockInterface $mock) => $mock
            ->shouldReceive('draftPost')->once()->andReturn($this->aiDraft()));

        $this->artisan('greplio:dispatch-weekly-post-drafts', ['--location' => $location->getKey()])->assertSuccessful();

        $run = BusinessContentGeneration::query()->sole();
        $item = BusinessContentItem::query()->sole();

        $this->assertSame('completed', $run->status);
        $this->assertSame($item->getKey(), $run->business_content_item_id);
        $this->assertSame('awaiting_approval', $item->status);
        $this->assertSame('gbp_post', $item->content_type);
        $this->assertStringContainsString('confirmed services', data_get($item->evidence, 'prepared_reason'));
        $this->assertNotNull(data_get($item->evidence, 'intended_publish_date'));
        $this->assertSame('deepseek-flash', data_get($item->evidence, 'model'));
        $this->assertSame(120, data_get($item->evidence, 'duration_ms'));

        $this->artisan('greplio:dispatch-weekly-post-drafts', ['--location' => $location->getKey()])->assertSuccessful();
        $this->assertSame(1, BusinessContentGeneration::query()->count());
        $this->assertSame(1, BusinessContentItem::query()->count());
    }

    public function test_no_confirmed_service_creates_no_run_and_no_ai_call(): void
    {
        $location = $this->business([]);
        $this->mock(ContentDrafter::class, fn (MockInterface $mock) => $mock->shouldNotReceive('draftPost'));

        $this->artisan('greplio:dispatch-weekly-post-drafts', ['--location' => $location->getKey()])->assertSuccessful();

        $this->assertDatabaseCount('business_content_generations', 0);
        $this->assertDatabaseCount('business_content_items', 0);
    }

    public function test_declined_service_and_stored_translation_are_excluded(): void
    {
        $location = $this->business(['Dental Cleaning']);
        GrowthOpportunityDecision::query()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->getKey(),
            'scope_key' => 'location:'.$location->getKey(),
            'business_key' => 'location:'.$location->getKey(),
            'subject_type' => 'service',
            'subject_key' => 'Dental Cleaning',
            'decision' => GrowthOpportunityDecision::NO,
            'decided_at' => now(),
        ]);
        BusinessFact::query()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->getKey(),
            'key' => 'service_aliases:dental cleaning',
            'version' => 1,
            'category' => 'service_alias',
            'value' => ['aliases' => ['Igienizare dentară']],
            'source_type' => BusinessFact::AI_HYPOTHESIS,
            'observed_at' => now(),
            'verification_status' => 'unverified',
        ]);

        $this->assertFalse(app(WeeklyPostDraftService::class)->due($location));
        $this->assertSame([], app(ContentManagerService::class)->topics($location)->all());
    }

    public function test_paused_and_disconnected_locations_are_not_dispatched(): void
    {
        $paused = $this->business(['Water Heater Repair']);
        BusinessAiState::query()->where('location_id', $paused->getKey())->update(['status' => 'paused']);
        $disconnected = $this->business(['Water Heater Repair']);
        $disconnected->update(['google_connection_status' => 'disconnected']);

        $weekly = app(WeeklyPostDraftService::class);
        $this->assertFalse($weekly->due($paused));
        $this->assertFalse($weekly->due($disconnected));
    }

    public function test_existing_subscription_rule_blocks_a_connected_location_without_entitlement(): void
    {
        config()->set('services.business_twin.require_subscription', true);
        $location = $this->business(['Water Heater Repair']);

        $this->assertFalse(app(WeeklyPostDraftService::class)->due($location));
    }

    public function test_owner_priority_wins_between_equally_uncovered_confirmed_services(): void
    {
        $location = $this->business(['Water Heater Repair', 'Drain Cleaning']);
        BusinessAiState::query()->where('location_id', $location->getKey())
            ->update(['objectives' => ['highest_priority' => ['Drain Cleaning']]]);

        $topic = app(ContentTopicSelector::class)->select($location);

        $this->assertSame('Drain Cleaning', $topic['related_service']);
        $this->assertTrue($topic['owner_priority']);
        $this->assertSame('stored_growth_opportunities', $topic['evidence']['source']);
    }

    public function test_competitor_only_branded_navigational_and_ambiguous_candidates_never_become_posts(): void
    {
        $location = $this->business(['Water Heater Repair']);
        $this->opportunity($location, 'Drain Cleaning', [
            'keyword' => 'near me',
            'competitor' => ['name' => 'Another Plumbing Co', 'offers' => 'Drain Cleaning'],
            'branded' => true,
            'navigational' => true,
        ]);

        $topic = app(ContentTopicSelector::class)->select($location);

        $this->assertSame('Water Heater Repair', $topic['related_service']);
        $this->assertStringNotContainsString('Drain Cleaning', $topic['topic']);
        $this->assertNotSame('near me', $topic['keyword_cluster']['keyword'] ?? null);
    }

    public function test_keyword_provider_outage_and_unavailable_volume_do_not_block_a_confirmed_service(): void
    {
        Http::preventStrayRequests();
        config()->set('services.dataforseo.api_key', '');
        config()->set('services.dataforseo.spending_paused', true);
        $location = $this->business(['Water Heater Repair']);

        $topic = app(ContentTopicSelector::class)->select($location);
        $result = app(WeeklyPostDraftService::class);

        $this->assertSame('Water Heater Repair', $topic['related_service']);
        $this->assertSame([], $topic['keyword_cluster']);
        $this->assertTrue($result->due($location));
        Http::assertNothingSent();
    }

    public function test_hosting_placeholder_website_does_not_turn_it_into_confirmed_offering(): void
    {
        $location = $this->business(['Water Heater Repair']);
        BusinessFact::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->getKey(),
            'key' => 'public_website_evidence',
            'category' => 'website',
            'value' => [
                'url' => 'https://hosting-placeholder.example',
                'observed_at' => now()->toIso8601String(),
                'services_mentioned' => [],
                'service_page_headings' => [],
                'emails' => [],
                'booking_links' => [],
                'phones' => [],
                'languages' => [],
            ],
            'fresh_until' => now()->addDay(),
        ]);

        $topic = app(ContentTopicSelector::class)->select($location);

        $this->assertSame('Water Heater Repair', $topic['related_service']);
        $this->assertNotEmpty(data_get($topic, 'evidence.verified_website_url'));
    }

    public function test_romanian_location_ignores_english_category_ids_as_service_identities(): void
    {
        $location = $this->business(['Igienizare dentară'], country: 'RO', locality: 'Iași', language: 'ro');
        GoogleCategoryLabel::query()->updateOrCreate([
            'canonical_id' => 'categories/gcid:dental_clinic',
            'region' => 'RO',
            'language' => 'ro',
        ], [
            'localized_label' => 'Clinică de stomatologie',
            'original_label' => 'Dental clinic',
            'source' => 'qa_fixture',
            'payload' => ['qa_fixture' => true],
            'observed_at' => now(),
        ]);
        $snapshot = $location->profileSnapshots()->firstOrFail();
        $snapshot->update([
            'normalized' => [
                ...$snapshot->normalized,
                'primary_category' => ['name' => 'categories/gcid:dental_clinic', 'displayName' => 'Dental clinic'],
            ],
        ]);

        $context = app(ContentManagerService::class)->businessContext($location);
        $topic = app(ContentTopicSelector::class)->select($location);

        $this->assertSame('Clinică de stomatologie', $context['category']);
        $this->assertNotSame('Dental clinic', $topic['related_service']);
        $this->assertSame('Igienizare dentară', $topic['related_service']);
    }

    public function test_local_timezone_controls_the_iso_week(): void
    {
        $location = $this->business(['Water Heater Repair'], country: 'US', locality: 'Chicago');
        BusinessTwinVersion::query()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->getKey(),
            'version' => 1,
            'identity' => ['place_id' => 'qa-place'],
            'public_profile' => ['location' => ['longitude' => -87.6298, 'address_info' => ['country_code' => 'US']]],
            'profile_observed_at' => now(),
        ]);

        $period = app(WeeklyPostDraftService::class)->period($location, Carbon::parse('2027-01-04 03:00:00 UTC'));

        $this->assertContains($period['timezone'], \DateTimeZone::listIdentifiers(\DateTimeZone::PER_COUNTRY, 'US'));
        $this->assertSame('2026-12-28', $period['week_start_date']);
        $this->assertSame('2027-01-03', $period['week_end_date']);
        $this->assertSame('2026-W53', $period['period_key']);
    }

    public function test_provider_failure_is_recorded_without_a_content_record_and_can_retry(): void
    {
        $location = $this->business(['Water Heater Repair']);
        $period = app(WeeklyPostDraftService::class)->period($location);
        $this->mock(ContentDrafter::class, fn (MockInterface $mock) => $mock
            ->shouldReceive('draftPost')->once()->andThrow(new AiBrainException('provider_error', 'Temporary failure')));

        $weekly = app(WeeklyPostDraftService::class);
        $result = $weekly->run($location, $period['period_key']);

        $this->assertSame('failed', $result['status']);
        $this->assertNull($result['content_item_id']);
        $this->assertDatabaseCount('business_content_items', 0);
        $this->assertFalse($weekly->due($location));
        Carbon::setTestNow(now()->addMinutes(6));
        $this->assertTrue($weekly->due($location));
    }

    public function test_authentication_failure_is_recorded_without_broken_content(): void
    {
        $location = $this->business(['Water Heater Repair']);
        $period = app(WeeklyPostDraftService::class)->period($location);
        $this->mock(ContentDrafter::class, fn (MockInterface $mock) => $mock
            ->shouldReceive('draftPost')->once()->andThrow(new AiBrainException('provider_error', 'AI provider request failed with HTTP 401')));

        $result = app(WeeklyPostDraftService::class)->run($location, $period['period_key']);

        $this->assertSame('failed', $result['status']);
        $this->assertDatabaseHas('business_content_generations', [
            'location_id' => $location->getKey(),
            'status' => 'failed',
            'failure_code' => 'provider_error',
        ]);
        $this->assertDatabaseCount('business_content_items', 0);
    }

    public function test_rate_limit_is_recorded_and_retry_state_is_preserved(): void
    {
        $location = $this->business(['Water Heater Repair']);
        $period = app(WeeklyPostDraftService::class)->period($location);
        $this->mock(ContentDrafter::class, fn (MockInterface $mock) => $mock
            ->shouldReceive('draftPost')->once()->andThrow(new AiBrainException('rate_limit', 'AI provider returned HTTP 429')));

        $result = app(WeeklyPostDraftService::class)->run($location, $period['period_key']);

        $this->assertSame('failed', $result['status']);
        $this->assertDatabaseHas('business_content_generations', [
            'location_id' => $location->getKey(),
            'status' => 'failed',
            'failure_code' => 'rate_limit',
        ]);
        $this->assertDatabaseCount('business_content_items', 0);
    }

    public function test_invalid_or_unsupported_output_is_rejected_without_broken_content(): void
    {
        $location = $this->business(['Teeth Whitening']);
        $period = app(WeeklyPostDraftService::class)->period($location);
        $this->mock(ContentDrafter::class, fn (MockInterface $mock) => $mock
            ->shouldReceive('draftPost')->once()->andReturn([
                ...$this->aiDraft(),
                'draft' => [
                    'headline' => 'Our guaranteed dental implants',
                    'body' => 'We guarantee dental implants and painless treatment.',
                    'call_to_action' => 'Book now',
                ],
            ]));

        $result = app(WeeklyPostDraftService::class)->run($location, $period['period_key']);

        $this->assertSame('failed', $result['status']);
        $this->assertDatabaseCount('business_content_items', 0);
        $this->assertDatabaseHas('business_content_generations', [
            'location_id' => $location->getKey(),
            'status' => 'failed',
            'failure_code' => 'generation_failed',
        ]);
        $next = app(ContentTopicSelector::class)->select($location);
        $this->assertNotSame('Questions to ask about Teeth Whitening', $next['topic']);
    }

    public function test_professional_role_and_internal_confirmation_wording_are_rejected(): void
    {
        $location = $this->business(['Igienizare dentară'], country: 'RO', locality: 'Iași', language: 'ro');
        $period = app(WeeklyPostDraftService::class)->period($location);
        $this->mock(ContentDrafter::class, fn (MockInterface $mock) => $mock
            ->shouldReceive('draftPost')->once()->andReturn([
                ...$this->aiDraft(),
                'draft' => [
                    'headline' => 'Igienizare dentară',
                    'body' => 'Medicul stomatolog poate recomanda igienizarea; acesta este un serviciu confirmat.',
                    'call_to_action' => 'Programează o consultație.',
                ],
            ]));

        $result = app(WeeklyPostDraftService::class)->run($location, $period['period_key']);

        $this->assertSame('failed', $result['status']);
        $this->assertDatabaseCount('business_content_items', 0);
    }

    public function test_unverified_contact_channel_is_rejected(): void
    {
        $location = $this->business(['Drain Cleaning']);
        $period = app(WeeklyPostDraftService::class)->period($location);
        $this->mock(ContentDrafter::class, fn (MockInterface $mock) => $mock
            ->shouldReceive('draftPost')->once()->andReturn([
                ...$this->aiDraft(),
                'draft' => [
                    'headline' => 'Drain cleaning questions',
                    'body' => 'Call the business to ask about drain cleaning.',
                    'call_to_action' => 'Call today.',
                ],
            ]));

        $result = app(WeeklyPostDraftService::class)->run($location, $period['period_key']);

        $this->assertSame('failed', $result['status']);
        $this->assertDatabaseCount('business_content_items', 0);
    }

    public function test_unconfirmed_daily_specials_estimates_and_offer_combinations_are_rejected(): void
    {
        $location = $this->business(['Mittagsmenü'], country: 'DE', locality: 'Berlin', language: 'de');
        $period = app(WeeklyPostDraftService::class)->period($location);
        $this->mock(ContentDrafter::class, fn (MockInterface $mock) => $mock
            ->shouldReceive('draftPost')->once()->andReturn([
                ...$this->aiDraft(),
                'draft' => [
                    'headline' => 'Tagesauswahl und Mittagsmenü',
                    'body' => 'Die Tagesauswahl lässt sich mit dem Mittagsmenü verbinden.',
                    'call_to_action' => 'Fragen Sie nach einem Kostenvoranschlag.',
                ],
            ]));

        $result = app(WeeklyPostDraftService::class)->run($location, $period['period_key']);

        $this->assertSame('failed', $result['status']);
        $this->assertDatabaseCount('business_content_items', 0);
    }

    public function test_unconfirmed_meat_options_and_table_service_are_rejected(): void
    {
        $location = $this->business(['Mittagsmenü'], country: 'DE', locality: 'Berlin', language: 'de');
        $period = app(WeeklyPostDraftService::class)->period($location);
        $this->mock(ContentDrafter::class, fn (MockInterface $mock) => $mock
            ->shouldReceive('draftPost')->once()->andReturn([
                ...$this->aiDraft(),
                'draft' => [
                    'headline' => 'Mittagstisch und Mittagsmenü in Berlin',
                    'body' => 'Das Mittagsmenü gehört zum bestätigten Angebot und ergänzt das Mittagsmenü; es ist als eigener Service geführt.',
                    'call_to_action' => 'Kommen Sie vorbei und besuchen Sie das Gasthaus.',
                ],
            ]));

        $result = app(WeeklyPostDraftService::class)->run($location, $period['period_key']);

        $this->assertSame('failed', $result['status']);
        $this->assertDatabaseCount('business_content_items', 0);
    }

    public function test_unsupported_claims_in_the_closing_action_are_rejected(): void
    {
        $errors = app(ContentPolicyGuard::class)->validatePost([
            'headline' => 'Mittagsmenü in Berlin',
            'body' => 'Fragen Sie nach dem angebotenen Mittagsmenü.',
            'call_to_action' => 'Besuchen Sie uns noch heute.',
        ]);

        $this->assertNotEmpty($errors);
        $this->assertStringContainsString('besuchen sie uns', implode(' ', $errors));
    }

    public function test_database_unique_key_prevents_two_workers_claiming_one_week(): void
    {
        $location = $this->business(['Water Heater Repair']);
        $period = app(WeeklyPostDraftService::class)->period($location);
        $row = [
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->getKey(),
            'period_key' => $period['period_key'],
            'week_start_date' => $period['week_start_date'],
            'week_end_date' => $period['week_end_date'],
            'timezone' => $period['timezone'],
            'status' => 'pending',
            'attempts' => 1,
            'started_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ];

        $this->assertSame(1, DB::table('business_content_generations')->insertOrIgnore($row));
        $this->assertSame(0, DB::table('business_content_generations')->insertOrIgnore([...$row, 'uuid' => (string) Str::uuid()]));
        $this->assertSame(1, BusinessContentGeneration::query()->count());
        $this->assertSame(
            (new GenerateWeeklyPostDraft($location->getKey(), $period['period_key']))->uniqueId(),
            (new GenerateWeeklyPostDraft($location->getKey(), $period['period_key']))->uniqueId(),
        );
    }

    public function test_consecutive_weeks_for_one_location_are_serialized_and_use_different_topics(): void
    {
        $location = $this->business(['Water Heater Repair', 'Drain Cleaning']);
        $this->mock(ContentDrafter::class, fn (MockInterface $mock) => $mock
            ->shouldReceive('draftPost')->twice()->andReturn($this->aiDraft()));
        $weekly = app(WeeklyPostDraftService::class);
        $previousAt = Carbon::parse('2026-12-25 12:00:00');
        $currentAt = Carbon::parse('2027-01-01 12:00:00');

        $previous = $weekly->period($location, $previousAt);
        $current = $weekly->period($location, $currentAt);
        $this->assertSame('completed', $weekly->run($location, $previous['period_key'], $previousAt)['status']);
        $this->assertSame('completed', $weekly->run($location, $current['period_key'], $currentAt)['status']);

        $items = BusinessContentItem::query()->orderBy('id')->get();
        $this->assertCount(2, $items);
        $this->assertNotSame($items[0]->title, $items[1]->title);
        $this->assertNotSame($items[0]->related_service, $items[1]->related_service);
        $this->assertStringStartsWith('Questions to ask', $items[0]->title);
        $this->assertStringStartsWith('What customers may want to know', $items[1]->title);
        $this->assertSame(2, BusinessContentGeneration::query()->where('status', 'completed')->count());
    }

    public function test_romanian_business_language_is_independent_of_dashboard_locale(): void
    {
        app()->setLocale('en');
        $location = $this->business(['Igienizare dentară'], country: 'RO', locality: 'Iași', language: 'ro');

        $context = app(ContentManagerService::class)->businessContext($location);

        $this->assertSame('Romanian', $context['language']);
        $this->assertSame('RO', $context['market']['country_code']);
        $this->assertSame(['Igienizare dentară'], $context['confirmed_services']);
    }

    public function test_declined_post_wording_is_skipped_for_the_next_angle(): void
    {
        $location = $this->business(['Water Heater Repair']);
        $period = app(WeeklyPostDraftService::class)->period($location);
        $this->mock(ContentDrafter::class, fn (MockInterface $mock) => $mock
            ->shouldReceive('draftPost')->once()->andReturn($this->aiDraft()));
        BusinessContentItem::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->getKey(),
            'content_type' => 'gbp_post',
            'status' => 'rejected',
            'title' => 'Questions to ask about Water Heater Repair',
            'related_service' => 'Water Heater Repair',
            'dedupe_key' => hash('sha256', $location->getKey().'|old'),
        ]);

        $topic = app(WeeklyPostDraftService::class)->run($location, $period['period_key']);

        $this->assertSame('completed', $topic['status']);
        $this->assertNotSame('Questions to ask about Water Heater Repair', BusinessContentItem::query()->latest('id')->first()->title);
    }

    /** @param array<int, string> $services */
    private function business(
        array $services,
        string $country = 'US',
        string $locality = 'Austin',
        string $language = 'en',
    ): Location {
        $tenant = $this->createTenant();
        $this->tenants[] = (int) $tenant->getKey();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->getKey(),
            'name' => 'QA fictional business',
            'bundle_team_id' => 'team-'.Str::uuid(),
            'google_account_id' => 'account-1',
            'google_location_id' => 'accounts/1/locations/'.$this->tenants[count($this->tenants) - 1],
            'google_connection_status' => 'connected',
            'google_connected_at' => now(),
        ]);
        BusinessAiState::factory()->create([
            'tenant_id' => $tenant->getKey(),
            'location_id' => $location->getKey(),
            'status' => 'active',
        ]);
        ProfileSnapshot::factory()->create([
            'tenant_id' => $tenant->getKey(),
            'location_id' => $location->getKey(),
            'provider' => 'bundle_social',
            'status' => 'completed',
            'normalized' => [
                'business_name' => 'QA fictional business',
                'primary_category' => ['name' => 'categories/gcid:plumber', 'displayName' => 'Plumber'],
                'address' => ['regionCode' => $country, 'locality' => $locality, 'languageCode' => $language],
                'service_items' => array_map(
                    fn (string $service): array => ['freeFormServiceItem' => ['label' => ['displayName' => $service]]],
                    $services,
                ),
            ],
            'capability_matrix' => ['service_list' => 'available'],
            'expires_at' => now()->addDay(),
        ]);

        return $location;
    }

    /** @param array<string, mixed> $evidence */
    private function opportunity(Location $location, string $offering, array $evidence): GrowthOpportunity
    {
        return GrowthOpportunity::query()->create([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->getKey(),
            'scope_key' => 'location:'.$location->getKey(),
            'business_key' => 'location:'.$location->getKey(),
            'opportunity_key' => 'qa-'.Str::uuid(),
            'snapshot_id' => 'qa-fixture',
            'rules_version' => 1,
            'generated_at' => now(),
            'evidence_fingerprint' => hash('sha256', $offering.(string) json_encode($evidence)),
            'type' => GrowthOpportunityEngine::TYPE_COMPETITOR_GAP,
            'opportunity_category' => 'market',
            'offering' => $offering,
            'keyword_cluster' => ['keyword' => $evidence['keyword'] ?? null],
            'title' => 'Competitor evidence for '.$offering,
            'summary' => 'Unconfirmed competitor-only scenario.',
            'why_it_matters' => 'Competitor evidence is not owner confirmation.',
            'evidence' => [...$evidence, 'service_available' => false],
            'score' => 70,
            'score_breakdown' => [
                'factors' => [],
                'weights' => [],
                'weighted_total' => 0,
                'applicable_weight' => 0.5,
                'missing_factors' => [],
                'raw_score' => 70,
            ],
            'confidence' => 80,
            'priority' => 'medium',
            'lifecycle_state' => 'detected',
            'detected_at' => now(),
        ]);
    }

    /** @return array<string, mixed> */
    private function aiDraft(): array
    {
        return [
            'draft' => [
                'headline' => 'A practical guide to your next service',
                'body' => 'Learn what to consider and contact the business when you are ready to discuss the service.',
                'call_to_action' => 'Contact the business for details',
            ],
            'provider' => 'deepseek',
            'model' => 'deepseek-flash',
            'prompt_version' => 3,
            'effective_prompt' => 'approved active prompt',
            'input_tokens' => 100,
            'output_tokens' => 70,
            'cost_usd' => 0.0005,
            'duration_ms' => 120,
            'provider_request_id' => 'request-qa-1',
            'business_evidence' => ['topic' => 'A practical guide'],
        ];
    }
}
