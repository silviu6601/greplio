<?php

namespace Tests\Feature;

use App\Models\ProviderPurchase;
use App\Services\ConfigService;
use App\Services\DataForSeo\DataForSeoClient;
use App\Services\DataForSeo\PurchaseLedger;
use App\Services\ProfileOptimization\ProfileOptimizationException;
use App\Services\Prospects\ProspectSettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\TestCase;

class DataForSeoPurchaseLedgerTest extends TestCase
{
    use RefreshDatabase;

    private const MAPS = '*/v3/serp/google/maps/live/advanced';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.dataforseo.login' => 'test', 'services.dataforseo.password' => 'test', 'services.dataforseo.environment' => 'dev']);
        Http::preventStrayRequests();
        ProviderPurchase::query()->delete();
    }

    public function test_an_identical_search_is_bought_once_and_answered_from_the_record(): void
    {
        Http::fake([self::MAPS => fn () => $this->answer(['title' => 'Demo'])]);

        $first = $this->grid(3);
        $second = $this->grid(3);

        Http::assertSentCount(3);
        $this->assertSame(0.0, $second[0]['cost_usd']);
        $this->assertSame($first[0]['items'], $second[0]['items']);
        $this->assertEqualsWithDelta(0.006, (float) ProviderPurchase::query()->sum('cost_usd'), 0.000001);
        Http::assertSent(fn (Request $request): bool => str_starts_with((string) ($request->data()[0]['tag'] ?? ''), 'greplio:dev:'));
    }

    public function test_a_partly_completed_grid_buys_only_the_refused_point_again(): void
    {
        $sent = 0;
        Http::fake([self::MAPS => function () use (&$sent) {
            return ++$sent === 2 ? Http::response(['status_code' => 20000, 'tasks' => [['status_code' => 50000, 'status_message' => 'Internal error.', 'cost' => 0]]]) : $this->answer();
        }]);

        $this->assertSame('provider_task_error', $this->grid(3)[1]['error']);
        $this->assertNull($this->grid(3)[1]['error']);

        Http::assertSentCount(4);
    }

    public function test_an_unanswered_request_is_held_and_not_sent_again(): void
    {
        $sent = 0;
        Http::fake([self::MAPS => function () use (&$sent): void {
            $sent++;
            throw new ConnectionException('timed out');
        }]);

        $this->grid(1);
        $again = $this->grid(1);

        $this->assertStringContainsString('held', $again[0]['error']);
        $this->assertSame('ambiguous', ProviderPurchase::query()->sole()->status);
        $this->assertSame(1, $sent);
    }

    public function test_a_request_already_claimed_by_another_worker_is_not_sent(): void
    {
        Http::fake([self::MAPS => fn () => $this->answer()]);
        $this->grid(1);
        // What a second worker finds while the first has not had its answer yet.
        ProviderPurchase::query()->update(['status' => 'pending', 'result' => null]);

        $this->assertStringContainsString('held', $this->grid(1)[0]['error']);
        Http::assertSentCount(1);
    }

    public function test_a_queued_task_is_fetched_after_a_restart_instead_of_being_bought_again(): void
    {
        $done = false;
        Http::fake([
            '*/reviews/task_post' => Http::response(['status_code' => 20000, 'tasks' => [['id' => 'task-9', 'status_code' => 20100, 'cost' => 0.00075]]]),
            '*/reviews/task_get/task-9' => function () use (&$done) {
                return Http::response(['status_code' => 20000, 'tasks' => [['status_code' => $done ? 20000 : 40602, 'result' => $done ? [['items' => []]] : null]]]);
            },
            '*' => Http::response(['status_code' => 20000, 'tasks' => [['result' => []]]]),
        ]);
        config(['services.prospect_intelligence.review_poll_attempts' => 1]);
        $client = app(DataForSeoClient::class);

        try {
            $client->googleReviewsLive('Austin, Texas', 'place-1', null);
            $this->fail('An unfinished task was reported as finished.');
        } catch (ProfileOptimizationException $e) {
            $this->assertSame('provider_pending', $e->category);
        }
        $done = true;
        $second = $client->googleReviewsLive('Austin, Texas', 'place-1', null);

        $this->assertSame('task-9', $second['task_id']);
        $this->assertSame(1, Http::recorded(fn (Request $r): bool => str_ends_with($r->url(), 'task_post'))->count());
        $this->assertSame('completed', ProviderPurchase::query()->sole()->status);
    }

    public function test_a_search_that_keeps_failing_stops_being_sent(): void
    {
        Http::fake([self::MAPS => Http::response(['status_code' => 20000, 'tasks' => [['status_code' => 50000, 'status_message' => 'Internal error.']]])]);

        for ($i = 0; $i < 6; $i++) {
            $this->grid(1);
        }

        Http::assertSentCount(3);
    }

    public function test_an_empty_balance_stops_further_submissions(): void
    {
        Http::fake([self::MAPS => Http::response(['status_code' => 20000, 'tasks' => [['status_code' => 40200, 'status_message' => 'Payment Required.']]])]);

        $this->grid(12);

        // The first group of six is answered; nothing after it is sent.
        Http::assertSentCount(6);
        // A later batch is refused point-by-point without sending another request.
        $this->assertSame('provider_out_of_funds', $this->grid(1)[0]['error']);
        Http::assertSentCount(6);
    }

    public function test_the_job_and_daily_safeguards_refuse_a_purchase_before_it_is_sent(): void
    {
        Http::fake([self::MAPS => fn () => $this->answer()]);
        config(['services.dataforseo.job_cap_usd' => 0.004]);
        Context::add('provider_reference', 'report:1');

        $results = $this->grid(3);

        $this->assertStringContainsString('job spending safeguard', $results[2]['error']);
        Context::forget('provider_reference');
        config(['services.dataforseo.daily_cap_usd' => 0.004]);
        $this->assertStringContainsString('daily spending safeguard', $this->grid(4)[3]['error']);
        Http::assertSentCount(2);
    }

    public function test_an_old_result_is_bought_again_and_both_purchases_are_kept(): void
    {
        Http::fake([self::MAPS => fn () => $this->answer()]);
        $this->grid(1);
        $this->travel(29)->days();
        $this->grid(1);

        Http::assertSentCount(2);
        $this->assertSame(2, ProviderPurchase::query()->count());
    }

    public function test_keyword_volume_already_bought_for_a_place_is_not_bought_again(): void
    {
        Http::fake([
            '*/search_volume/live' => Http::response(['status_code' => 20000, 'tasks' => [['status_code' => 20000, 'cost' => 0.09, 'result' => [['keyword' => 'plumber', 'search_volume' => 90], ['keyword' => 'drain repair', 'search_volume' => 10]]]]]),
            '*' => Http::response(['status_code' => 20000, 'tasks' => [['result' => [['location_code' => 7, 'location_name' => 'Austin,Texas,United States', 'location_type' => 'City']]]]]),
        ]);
        $client = app(DataForSeoClient::class);
        $client->keywordSearchVolumeLive(['plumber', 'drain repair'], 'Austin', 'United States', 'en');
        $again = $client->keywordSearchVolumeLive(['Drain Repair'], 'Austin', 'United States', 'en');

        $this->assertSame(0.0, $again['cost_usd']);
        $this->assertSame(10, $again['items'][0]['search_volume']);
        $this->assertSame(1, Http::recorded(fn (Request $r): bool => $r->method() === 'POST')->count());
    }

    public function test_a_queued_search_not_ready_in_time_is_fetched_later_without_a_second_purchase(): void
    {
        config(['services.dataforseo.maps_mode' => 'standard', 'services.dataforseo.standard_wait_seconds' => 0]);
        $ready = false;
        Http::fake([
            '*/maps/task_post' => Http::response(['status_code' => 20000, 'tasks' => [['id' => 'q1', 'status_code' => 20100, 'cost' => 0.0006], ['id' => 'q2', 'status_code' => 20100, 'cost' => 0.0006]]]),
            '*/maps/task_get/advanced/*' => function () use (&$ready) {
                return Http::response(['status_code' => 20000, 'tasks' => [['status_code' => $ready ? 20000 : 40602, 'result' => [['items' => []]]]]]);
            },
        ]);

        $this->assertSame('pending_at_provider', $this->grid(2)[0]['error']);
        $ready = true;
        $this->assertNull($this->grid(2)[1]['error']);

        $this->assertSame(1, Http::recorded(fn (Request $r): bool => str_ends_with($r->url(), 'task_post'))->count());
        $this->assertEqualsWithDelta(0.0012, (float) ProviderPurchase::query()->sum('cost_usd'), 0.000001);
    }

    public function test_reconciliation_recovers_a_task_the_provider_holds_and_releases_one_it_never_saw(): void
    {
        config(['services.dataforseo.maps_mode' => 'standard', 'services.dataforseo.standard_wait_seconds' => 0]);
        Http::fake(['*/maps/task_post' => function (): void {
            throw new ConnectionException('timed out');
        }]);
        $this->grid(2);
        $first = ProviderPurchase::query()->orderBy('id')->first();
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake([
            '*/v3/serp/id_list' => Http::response(['status_code' => 20000, 'tasks' => [['status_code' => 20000, 'result' => [['id' => 'found-1', 'url' => '/v3/serp/google/maps/task_post', 'cost' => 0.0006, 'metadata' => $first->params]]]]]),
            '*/user_data' => Http::response(['status_code' => 20000, 'tasks' => [['result' => [['money' => ['balance' => 40]]]]]]),
        ]);

        $this->travel(7)->hours();
        $this->artisan('dataforseo:spend', ['--reconcile' => true])->assertSuccessful();

        $this->assertSame(['submitted', 'failed'], ProviderPurchase::query()->orderBy('id')->pluck('status')->all());
        $this->assertSame('found-1', $first->refresh()->task_id);
    }

    public function test_the_administrators_pause_stops_purchases(): void
    {
        app(ConfigService::class)->set('services.prospect_intelligence.paused', '1');
        $this->assertTrue(app(ProspectSettingsService::class)->paused());

        $this->expectException(ProfileOptimizationException::class);
        $this->grid(1);
    }

    public function test_nothing_is_bought_when_the_deployment_is_not_stated(): void
    {
        Http::fake([self::MAPS => fn () => $this->answer()]);
        config(['services.dataforseo.environment' => null]);

        $this->assertStringContainsString('DATAFORSEO_ENVIRONMENT', $this->grid(1)[0]['error']);
        Http::assertNothingSent();
    }

    public function test_the_record_keeps_attribution_history_and_reuse_after_the_answer_is_purged(): void
    {
        Http::fake([self::MAPS => fn () => $this->answer(), '*/user_data' => Http::response(['status_code' => 20000, 'tasks' => [['result' => [['money' => ['balance' => 40]]]]]])]);
        Context::add('provider_reference', 'report:7');
        Context::add('provider_business', 'place-7');
        $this->grid(1);
        $this->grid(1);

        $row = ProviderPurchase::query()->sole();
        $this->assertSame(['greplio', 'dev', 'report:7', 'place-7', 1], [$row->project, $row->environment, $row->reference, $row->business, $row->reuses]);
        $this->assertSame(['pending', 'completed'], array_column($row->history, 'status'));

        $this->travel(31)->days();
        $this->artisan('dataforseo:spend')->assertSuccessful();

        $this->assertNull($row->refresh()->result);
        $this->assertEqualsWithDelta(0.002, (float) $row->cost_usd, 0.000001);
    }

    public function test_keywords_the_provider_would_reject_are_left_out_of_the_batch(): void
    {
        Http::fake([
            '*/search_volume/live' => Http::response(['status_code' => 20000, 'tasks' => [['status_code' => 20000, 'cost' => 0.09, 'result' => []]]]),
            '*' => Http::response(['status_code' => 20000, 'tasks' => [['result' => [['location_code' => 7, 'location_name' => 'Austin,Texas,United States', 'location_type' => 'City']]]]]),
        ]);
        app(DataForSeoClient::class)->keywordSearchVolumeLive(['Plumber ', 'plumber', str_repeat('a', 81), 'one two three four five six seven eight nine ten eleven'], 'Austin', 'United States', 'en');

        Http::assertSent(fn (Request $r): bool => $r->method() !== 'POST' || $r->data()[0]['keywords'] === ['plumber']);
    }

    public function test_a_retry_is_counted_on_the_day_it_is_sent_and_keeps_the_earlier_charge(): void
    {
        $ledger = app(PurchaseLedger::class);
        $first = $ledger->claim('v3/serp/google/maps/task_post', ['keyword' => 'plumber'], 0.0006);
        $ledger->submitted($first, 'task-1', 0.0006);
        $ledger->failed($first, 'The task failed.', 0.0);
        $this->assertEqualsWithDelta(0.0006, (float) $first->refresh()->cost_usd, 0.0000001);

        $this->travel(2)->days();
        $retry = $ledger->claim('v3/serp/google/maps/task_post', ['keyword' => 'plumber'], 0.0006);

        $this->assertNotSame($first->id, $retry->id);
        $this->assertSame(2, $retry->attempts);
        $this->assertNull($retry->cost_usd);
        $this->assertTrue($retry->created_at->isToday());
        $this->assertEqualsWithDelta(0.0006, (float) $first->refresh()->cost_usd, 0.0000001);
    }

    public function test_a_gateway_page_on_a_task_submission_is_held_not_bought_again(): void
    {
        $posts = 0;
        Http::fake(['*' => function (Request $request) use (&$posts) {
            if ($request->method() === 'POST') {
                $posts++;

                return Http::response('<html>Bad gateway</html>', 502);
            }

            return Http::response(['status_code' => 20000, 'tasks' => [['result' => [['location_code' => 7, 'location_name' => 'Austin,Texas,United States', 'location_type' => 'City']]]]]);
        }]);

        foreach ([1, 2] as $attempt) {
            try {
                app(DataForSeoClient::class)->googleMyBusinessUpdatesLive('Austin', 'place-1', null, 'en');
                $this->fail('Nothing was published to read.');
            } catch (ProfileOptimizationException) {
            }
        }

        $this->assertSame(1, $posts);
        $this->assertSame('ambiguous', ProviderPurchase::query()->sole()->status);
    }

    public function test_an_unfinished_task_is_pending_not_empty_and_is_fetched_later(): void
    {
        $posts = 0;
        $ready = false;
        Http::fake(['*' => function (Request $request) use (&$posts, &$ready) {
            if (str_contains($request->url(), 'task_post')) {
                $posts++;

                return Http::response(['status_code' => 20000, 'tasks' => [['id' => 'task-9', 'status_code' => 20100, 'cost' => 0.003]]]);
            }
            if (str_contains($request->url(), 'task_get')) {
                return Http::response(['status_code' => 20000, 'tasks' => [$ready ? ['status_code' => 20000, 'result' => [['items' => []]]] : ['status_code' => 40602]]]);
            }

            return Http::response(['status_code' => 20000, 'tasks' => [['result' => [['location_code' => 7, 'location_name' => 'Austin,Texas,United States', 'location_type' => 'City']]]]]);
        }]);
        Sleep::fake();

        try {
            app(DataForSeoClient::class)->googleMyBusinessUpdatesLive('Austin', 'place-1', null, 'en');
            $this->fail('An unfinished task was reported as finished.');
        } catch (ProfileOptimizationException $e) {
            $this->assertSame('provider_pending', $e->category);
        }
        $ready = true;
        app(DataForSeoClient::class)->googleMyBusinessUpdatesLive('Austin', 'place-1', null, 'en');

        $this->assertSame(1, $posts);
        $this->assertSame('completed', ProviderPurchase::query()->sole()->status);
    }

    public function test_a_network_error_while_reading_a_paid_task_leaves_it_pending(): void
    {
        Http::fake(['*' => function (Request $request) {
            if (str_contains($request->url(), 'task_post')) {
                return Http::response(['status_code' => 20000, 'tasks' => [['id' => 'task-9', 'status_code' => 20100, 'cost' => 0.003]]]);
            }
            if (str_contains($request->url(), 'task_get')) {
                return Http::response('<html>Bad gateway</html>', 502);
            }

            return Http::response(['status_code' => 20000, 'tasks' => [['result' => [['location_code' => 7, 'location_name' => 'Austin,Texas,United States', 'location_type' => 'City']]]]]);
        }]);

        try {
            app(DataForSeoClient::class)->googleMyBusinessUpdatesLive('Austin', 'place-1', null, 'en');
            $this->fail('A task that could not be read was reported as finished.');
        } catch (ProfileOptimizationException $e) {
            $this->assertSame('provider_pending', $e->category);
        }
        $this->assertSame('submitted', ProviderPurchase::query()->sole()->status);
    }

    public function test_an_approved_run_cannot_pass_its_combined_ceiling_even_across_days(): void
    {
        config(['services.dataforseo.execution' => 'run-1', 'services.dataforseo.execution_cap_usd' => 0.004]);
        $ledger = app(PurchaseLedger::class);
        Context::add('provider_reference', 'report:1');
        $ledger->claim('v3/serp/google/maps/task_post', ['keyword' => 'a'], 0.002);
        $this->travel(2)->days();
        Context::add('provider_reference', 'report:2');
        $ledger->claim('v3/serp/google/maps/task_post', ['keyword' => 'b'], 0.002);

        $this->assertSame(['run-1:report:1', 'run-1:report:2'], ProviderPurchase::query()->orderBy('id')->pluck('reference')->all());
        $this->expectExceptionMessage('execution spending safeguard');
        $ledger->claim('v3/serp/google/maps/task_post', ['keyword' => 'c'], 0.002);
    }

    public function test_a_task_the_provider_never_finishes_stops_being_waited_for_and_is_not_rebought(): void
    {
        $ledger = app(PurchaseLedger::class);
        $row = $ledger->claim('v3/serp/google/maps/task_post', ['keyword' => 'a'], 0.0006);
        $ledger->submitted($row, 'task-1', 0.0006);
        $this->assertFalse($ledger->abandonIfStale($row));
        $this->travel(2)->hours();
        $this->assertTrue($ledger->abandonIfStale($row));
        $this->assertEqualsWithDelta(0.0006, (float) $row->refresh()->cost_usd, 0.0000001);

        $this->expectExceptionMessage('held');
        $ledger->claim('v3/serp/google/maps/task_post', ['keyword' => 'a'], 0.0006);
    }

    public function test_the_paid_closing_run_needs_the_approved_ceiling_and_leaves_the_pause_alone(): void
    {
        config(['services.dataforseo.spending_paused' => true]);
        $this->artisan('growth-report:close', ['reports' => [1]])->assertFailed();
        $this->artisan('growth-report:close', ['reports' => [1], '--authorized-usd' => 2.5])->assertFailed();

        Http::assertNothingSent();
        $this->assertTrue(config('services.dataforseo.spending_paused'));
    }

    public function test_a_recent_unanswered_request_is_not_freed_by_an_empty_provider_list(): void
    {
        $ledger = app(PurchaseLedger::class);
        $row = $ledger->claim('v3/serp/google/maps/live/advanced', ['keyword' => 'plumber'], 0.002);
        $ledger->ambiguous($row, 'timed out');
        Http::fake(['*/user_data' => Http::response(['status_code' => 20000, 'tasks' => [['result' => [['money' => ['balance' => 40]]]]]]), '*/id_list' => Http::response(['status_code' => 20000, 'tasks' => [['status_code' => 20000, 'result' => []]]])]);

        $this->artisan('dataforseo:spend --reconcile')->assertSuccessful();
        $this->assertSame('ambiguous', $row->refresh()->status);

        $this->travel(7)->hours();
        $this->artisan('dataforseo:spend --reconcile')->assertSuccessful();
        $this->assertSame('failed', $row->refresh()->status);
    }

    public function test_the_test_environment_has_no_provider_credentials(): void
    {
        $this->assertSame('', (string) env('DATAFORSEO_LOGIN'));
    }

    public function test_a_renamed_resume_reuses_the_existing_task_instead_of_buying_again(): void
    {
        $ledger = app(PurchaseLedger::class);
        Context::add('provider_period', 'growth-04-1-4-fresh');
        $first = $ledger->claim('v3/serp/google/maps/task_post', ['keyword' => 'dentist', 'language_code' => 'ro'], 0.0006);
        $ledger->submitted($first, 'task-1', 0.0006);

        Context::add('provider_period', 'growth-04-1-5-fresh');
        $resume = $ledger->claim('v3/serp/google/maps/task_post', ['keyword' => 'dentist', 'language_code' => 'ro'], 0.0006);

        $this->assertSame($first->id, $resume->id);
        $this->assertSame('submitted', $resume->status);
        $this->assertSame('task-1', $resume->task_id);
        $this->assertSame(1, ProviderPurchase::query()->count());
    }

    public function test_an_explicit_fresh_run_supersedes_a_completed_answer_but_not_a_queued_task(): void
    {
        $ledger = app(PurchaseLedger::class);
        $row = $ledger->claim('v3/serp/google/maps/task_post', ['keyword' => 'dentist'], 0.0006);
        $ledger->submitted($row, 'task-1', 0.0006);
        $ledger->completed($row, [['title' => 'Demo']], 0.0006, 'task-1');

        Context::add('provider_fresh', true);
        $fresh = $ledger->claim('v3/serp/google/maps/task_post', ['keyword' => 'dentist'], 0.0006);

        $this->assertNotSame($row->id, $fresh->id);
        $this->assertSame('pending', $fresh->status);
        $this->assertNull($row->refresh()->active_key);

        // A task still queued at the provider is fetched, never bought a second time.
        $queued = $ledger->claim('v3/serp/google/maps/task_post', ['keyword' => 'dentist', 'language_code' => 'ro'], 0.0006);
        $ledger->submitted($queued, 'task-2', 0.0006);
        $again = $ledger->claim('v3/serp/google/maps/task_post', ['keyword' => 'dentist', 'language_code' => 'ro'], 0.0006);

        $this->assertSame('task-2', $again->task_id);
        $this->assertSame(3, ProviderPurchase::query()->count());
    }

    /** @return array<int, array<string, mixed>> */
    private function grid(int $points): array
    {
        return app(DataForSeoClient::class)->googleMapsLiveAdvancedBatch(array_map(
            fn (int $i): array => ['keyword' => 'plumber', 'location_name' => 'x', 'language' => 'en', 'depth' => 20, 'coordinates' => [30.0 + $i / 100, -97.0]],
            range(0, $points - 1),
        ));
    }

    private function answer(array ...$items): mixed
    {
        return Http::response(['status_code' => 20000, 'tasks' => [['id' => 'live-1', 'status_code' => 20000, 'cost' => 0.002, 'result' => [['items' => $items]]]]]);
    }
}
