<?php

namespace App\Services\DataForSeo;

use App\Models\ProviderPurchase;
use App\Services\ProfileOptimization\ProfileOptimizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Log;

/**
 * One durable row for every chargeable request, written before it is sent. An identical
 * request is answered from the row, fetched by its task identifier, or held: never
 * bought twice because a job, worker or person asked again.
 */
class PurchaseLedger
{
    /** Refusals made here or before sending: nothing was charged. */
    public const NOT_SENT = ['provider_paused', 'provider_out_of_funds', 'provider_held', 'provider_safeguard', 'provider_attempts_exhausted', 'provider_not_configured'];

    /**
     * A row with status "completed" is reused, "submitted" is fetched by task id, "pending" is to be sent.
     *
     * @param  array<string, mixed>  $params
     */
    public function claim(string $endpoint, array $params, float $estimate): ProviderPurchase
    {
        $key = $this->key($endpoint, $params);
        $row = ProviderPurchase::query()->where('active_key', $key)->first();

        if ($row !== null && $row->status === 'completed' && $row->fetched_at->lt(now()->subDays($this->reuseDays($endpoint)))) {
            ProviderPurchase::query()->whereKey($row->id)->update(['active_key' => null]);
            $row = null;
        }
        if ($row !== null && ($row->status === 'completed' || ($row->status === 'submitted' && $row->task_id !== null))) {
            return $row;
        }
        if ($row !== null && $row->status !== 'failed') {
            // Sent, or about to be, with no answer on record: it may have been charged.
            throw new ProfileOptimizationException('provider_held', 'This request is held until it is reconciled with the provider.');
        }
        if ($row !== null && $row->attempts >= (int) config('services.dataforseo.max_attempts', 3) && $row->updated_at->gt(now()->subDay())) {
            throw new ProfileOptimizationException('provider_attempts_exhausted', 'This request has failed too often today and is not sent again.');
        }

        return Cache::lock('dataforseo:spend', 30)->block(20, function () use ($row, $key, $endpoint, $params, $estimate): ProviderPurchase {
            $this->assertWithinSafeguards($estimate);
            $values = ['status' => 'pending', 'estimated_usd' => $estimate, 'reference' => $this->reference(), 'environment' => $this->environment(), 'error' => null];

            if ($row !== null) {
                $claimed = ProviderPurchase::query()->whereKey($row->id)->where('status', 'failed')->update($values + ['attempts' => $row->attempts + 1]);

                return $claimed === 1 ? $row->refresh() : throw new ProfileOptimizationException('provider_held', 'This request is already being bought.');
            }
            try {
                return ProviderPurchase::query()->create($values + ['active_key' => $key, 'request_hash' => $key, 'endpoint' => $endpoint, 'params' => $params, 'attempts' => 1]);
            } catch (UniqueConstraintViolationException) {
                throw new ProfileOptimizationException('provider_held', 'This request is already being bought.');
            }
        });
    }

    public function submitted(ProviderPurchase $row, string $taskId, ?float $cost): void
    {
        $row->update(['status' => 'submitted', 'task_id' => $taskId, 'cost_usd' => $cost]);
    }

    /** @param  array<int, mixed>  $items */
    public function completed(ProviderPurchase $row, array $items, ?float $cost, ?string $taskId = null): void
    {
        $row->update(['status' => 'completed', 'result' => ProviderPurchase::pack($items), 'cost_usd' => $cost ?? $row->cost_usd, 'task_id' => $taskId ?: $row->task_id, 'fetched_at' => now()]);
    }

    /** The provider answered and said no. */
    public function failed(ProviderPurchase $row, string $reason, ?float $cost = 0.0): void
    {
        $row->update(['status' => 'failed', 'cost_usd' => $cost, 'error' => mb_substr($reason, 0, 300)]);
    }

    /** No usable answer: the provider may or may not have charged. */
    public function ambiguous(ProviderPurchase $row, string $reason): void
    {
        $row->update(['status' => 'ambiguous', 'error' => mb_substr($reason, 0, 300)]);
        Log::warning('DataForSEO request has no answer; held for reconciliation.', ['purchase' => $row->id]);
    }

    /**
     * Keyword volume already bought for this place, whichever call bought it.
     *
     * @param  array<int, string>  $keywords
     * @return array{items: array<int, mixed>, missing: array<int, string>}
     */
    public function volumes(string $endpoint, array $keywords, int $locationCode, string $language): array
    {
        $wanted = array_fill_keys(array_map(fn (string $k): string => mb_strtolower(trim($k)), $keywords), true);
        $items = [];
        $rows = ProviderPurchase::query()->where('endpoint', $endpoint)->where('status', 'completed')
            ->where('fetched_at', '>=', now()->subDays($this->reuseDays($endpoint)))->latest('fetched_at')->cursor();

        foreach ($rows as $row) {
            if ((int) ($row->params['location_code'] ?? 0) !== $locationCode || ($row->params['language_code'] ?? '') !== $language) {
                continue;
            }
            $found = collect($row->items())->keyBy(fn (array $item): string => mb_strtolower((string) ($item['keyword'] ?? '')));
            foreach ((array) $row->params['keywords'] as $asked) {
                $asked = mb_strtolower(trim((string) $asked));
                if (isset($wanted[$asked])) {
                    unset($wanted[$asked]);
                    $found->has($asked) && $items[] = $found[$asked];
                }
            }
        }

        return ['items' => $items, 'missing' => array_map(strval(...), array_keys($wanted))];
    }

    public function environment(): string
    {
        return (string) (config('services.dataforseo.environment') ?: app()->environment());
    }

    public function reference(): ?string
    {
        return Context::get('provider_reference');
    }

    /** Sent to the provider with the request, so a shared account can be attributed. */
    public function tag(): string
    {
        return mb_substr('greplio:'.$this->environment().':'.($this->reference() ?? '-'), 0, 255);
    }

    private function assertWithinSafeguards(float $estimate): void
    {
        $spent = fn ($query): float => (float) $query->sum(\DB::raw('coalesce(cost_usd, estimated_usd)'));
        $limits = ['daily' => [(float) config('services.dataforseo.daily_cap_usd', 10), fn () => ProviderPurchase::query()->where('created_at', '>=', now()->startOfDay())]];

        if (($reference = $this->reference()) !== null) {
            $limits['job'] = [(float) config('services.dataforseo.job_cap_usd', 4), fn () => ProviderPurchase::query()->where('reference', $reference)->where('created_at', '>=', now()->startOfDay())];
        }
        foreach ($limits as $name => [$cap, $query]) {
            if ($cap > 0 && $spent($query()) + $estimate > $cap + 0.000001) {
                Log::critical("DataForSEO {$name} spending safeguard reached.", ['cap_usd' => $cap]);

                throw new ProfileOptimizationException('provider_safeguard', "The {$name} spending safeguard stopped this request.");
            }
        }
    }

    private function reuseDays(string $endpoint): int
    {
        // Market measurements hold for the period; a listing's own reviews and posts change daily.
        $listing = str_contains($endpoint, 'business_data/google');

        return (int) config('services.dataforseo.reuse_days.'.($listing ? 'listing' : 'market'), $listing ? 1 : 28);
    }

    /** @param  array<string, mixed>  $params */
    private function key(string $endpoint, array $params): string
    {
        $params = Arr::except($params, ['tag', 'priority', 'postback_url', 'pingback_url']);
        // Live and queued map searches measure the same thing.
        $endpoint = preg_replace('#/(live/advanced|task_post)$#', '', $endpoint);

        foreach (['keyword', 'language_code'] as $field) {
            isset($params[$field]) && $params[$field] = mb_strtolower(trim((string) $params[$field]));
        }
        if (isset($params['keywords'])) {
            $params['keywords'] = collect($params['keywords'])->map(fn ($k): string => mb_strtolower(trim((string) $k)))->sort()->values()->all();
        }
        ksort($params);

        return hash('sha256', $endpoint.'|'.json_encode($params));
    }
}
