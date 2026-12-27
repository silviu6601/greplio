<?php

namespace Tests\Feature;

use App\Models\ProviderPurchase;
use App\Services\DataForSeo\DataForSeoClient;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;
use Throwable;

/** Two real processes with their own database connections; no transaction hides one from the other. */
class DataForSeoConcurrencyTest extends TestCase
{
    private const POINTS = 6;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertStringContainsString('test', DB::connection()->getDatabaseName());
        if (! Schema::hasColumn('provider_purchases', 'valid_until')) {
            $this->artisan('migrate:fresh');
        }
        ProviderPurchase::query()->delete();
        config(['services.dataforseo.login' => 'test', 'services.dataforseo.password' => 'test', 'services.dataforseo.environment' => 'testing']);
    }

    protected function tearDown(): void
    {
        ProviderPurchase::query()->delete();
        parent::tearDown();
    }

    public function test_two_workers_asking_at_once_send_each_request_once(): void
    {
        [$sent, $start] = $this->race(10.0);

        $this->assertSame(self::POINTS, $sent);
        $this->assertSame(self::POINTS, ProviderPurchase::query()->count());
    }

    public function test_two_workers_cannot_spend_the_same_money_past_a_safeguard(): void
    {
        [$sent] = $this->race(0.006);

        $this->assertSame(3, $sent);
        $this->assertEqualsWithDelta(0.006, (float) ProviderPurchase::query()->sum('estimated_usd'), 0.000001);
    }

    /** @return array{0: int, 1: float} requests sent by both workers together, and the start time */
    private function race(float $dailyCap): array
    {
        if (! function_exists('pcntl_fork')) {
            $this->markTestSkipped('pcntl is not available.');
        }
        config(['services.dataforseo.daily_cap_usd' => $dailyCap]);
        $log = tempnam(sys_get_temp_dir(), 'dfs-race');
        $start = microtime(true) + 0.5;
        $workers = [];
        DB::purge();

        for ($worker = 0; $worker < 2; $worker++) {
            $pid = pcntl_fork();
            if ($pid === 0) {
                // A child must never return into the test runner, whatever happens in it.
                try {
                    Http::fake(function () use ($log) {
                        file_put_contents($log, "sent\n", FILE_APPEND);
                        usleep(100_000);

                        return Http::response(['status_code' => 20000, 'tasks' => [['status_code' => 20000, 'cost' => 0.002, 'result' => []]]]);
                    });
                    time_sleep_until($start);
                    app(DataForSeoClient::class)->googleMapsLiveAdvancedBatch(array_map(
                        fn (int $i): array => ['keyword' => 'plumber', 'location_name' => 'x', 'language' => 'en', 'depth' => 20, 'coordinates' => [30.0 + $i / 100, -97.0]],
                        range(0, self::POINTS - 1),
                    ), 1);
                } catch (Throwable $e) {
                    file_put_contents($log, 'error '.$e->getMessage()."\n", FILE_APPEND);
                } finally {
                    posix_kill(getmypid(), SIGKILL);
                }
            }
            $workers[] = $pid;
        }
        foreach ($workers as $pid) {
            pcntl_waitpid($pid, $status);
        }
        $written = (string) file_get_contents($log);
        unlink($log);
        $this->assertStringNotContainsString('error ', $written);
        $sent = substr_count($written, "sent\n");

        return [$sent, $start];
    }
}
