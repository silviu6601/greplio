<?php

namespace App\Services\Greplio\Ntfy;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Step 20B — bounded ntfy health/readiness state.
 *
 * Page renders never perform an ntfy HTTP request. Reachability is cached
 * with a short TTL and refreshed only by explicit diagnostics or delivery
 * operations.
 */
class GreplioNtfyHealthService
{
    private const CACHE_KEY = 'greplio.ntfy.health';

    public function reachable(): bool
    {
        return Cache::remember(
            self::CACHE_KEY,
            (int) config('services.greplio.ntfy.health_ttl_seconds', 60),
            fn (): bool => $this->check(),
        );
    }

    public function refresh(): bool
    {
        $reachable = $this->check();
        Cache::put(self::CACHE_KEY, $reachable, (int) config('services.greplio.ntfy.health_ttl_seconds', 60));

        return $reachable;
    }

    public function forget(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    private function check(): bool
    {
        if (! (bool) config('services.greplio.ntfy.enabled', false)) {
            return false;
        }

        $baseUrl = rtrim((string) config('services.greplio.ntfy.base_url', ''), '/');
        if ($baseUrl === '') {
            return false;
        }

        try {
            $response = Http::acceptJson()
                ->timeout((float) config('services.greplio.ntfy.health_timeout_seconds', 3))
                ->connectTimeout(2)
                ->get($baseUrl.'/v1/health');

            return $response->successful()
                && ($response->json('healthy') ?? false) === true;
        } catch (Throwable) {
            return false;
        }
    }
}
