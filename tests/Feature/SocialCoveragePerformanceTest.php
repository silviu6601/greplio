<?php

namespace Tests\Feature;

use App\Models\Location;
use App\Services\Greplio\BundleSocial\ArrayBundleSocialClient;
use App\Services\Greplio\BundleSocial\BundleSocialClientInterface;
use App\Services\Greplio\BundleSocial\SocialCoverageService;
use Illuminate\Support\Facades\DB;

class SocialCoveragePerformanceTest extends FeatureTest
{
    public function test_100_location_coverage_query_has_no_n_plus_one_provider_calls(): void
    {
        $client = new ArrayBundleSocialClient;
        $this->app->instance(BundleSocialClientInterface::class, $client);

        $tenant = $this->createTenant();
        Location::factory()->count(100)->create(['tenant_id' => $tenant->id]);

        DB::enableQueryLog();
        $result = app(SocialCoverageService::class)->forTenant($tenant);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertSame(100, $result['locations']);
        $this->assertLessThanOrEqual(5, count($queries));
    }
}
