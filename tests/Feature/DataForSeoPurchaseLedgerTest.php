<?php

namespace Tests\Feature;

use App\Models\ProviderPurchase;
use App\Services\ConfigService;
use App\Services\DataForSeo\DataForSeoClient;
use App\Services\ProfileOptimization\ProfileOptimizationException;
use App\Services\Prospects\ProspectSettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Http;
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

        $client->googleReviewsLive('Austin, Texas', 'place-1', null);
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
        $this->expectException(ProfileOptimizationException::class);
        $this->grid(1);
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

    public function test_the_test_environment_has_no_provider_credentials(): void
    {
        $this->assertSame('', (string) env('DATAFORSEO_LOGIN'));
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
