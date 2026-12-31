<?php

namespace App\Services\DataForSeo;

use App\Models\ProviderPurchase;
use App\Services\ProfileOptimization\ProfileOptimizationException;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * One durable row for every chargeable request, written before it is sent. An identical
 * request is answered from the row, fetched by its task identifier, or held: never
 * bought twice because a job, worker or person asked again.
 */
class PurchaseLedger
{
    /** Refusals made here or before sending: nothing was charged. */
    public const NOT_SENT = ['provider_unattributed', 'provider_paused', 'provider_out_of_funds', 'provider_held', 'provider_safeguard', 'provider_attempts_exhausted', 'provider_not_configured'];

    /**
     * A row with status "completed" is reused, "submitted" is fetched by task id, "pending" is to be sent.
     *
     * @param  array<string, mixed>  $params
     */
    public function claim(string $endpoint, array $params, float $estimate): ProviderPurchase
    {
        if ($this->environment() === '') {
            throw new ProfileOptimizationException('provider_unattributed', 'DATAFORSEO_ENVIRONMENT is not set, so spending could not be attributed.');
        }
        $key = $this->key($endpoint, $params);
        $row = ProviderPurchase::query()->where('active_key', $key)->first();

        // An explicit fresh run supersedes a completed answer so the same measurement can be taken
        // again; a task already queued at the provider is still fetched, never bought a second time.
        if ($row !== null && $row->status === 'completed' && $this->fresh()) {
            ProviderPurchase::query()->whereKey($row->id)->update(['active_key' => null]);
            $row = null;
        }
        if ($row !== null && $row->status === 'completed' && ($row->result === null || $row->valid_until->isPast())) {
            ProviderPurchase::query()->whereKey($row->id)->update(['active_key' => null]);
            $row = null;
        }
        if ($row !== null && $row->status === 'abandoned' && $row->updated_at->lt(now()->subDays($this->reuseDays($row->endpoint)))) {
            ProviderPurchase::query()->whereKey($row->id)->update(['active_key' => null]);
            $row = null;
        }
        if ($row !== null && ($row->status === 'completed' || ($row->status === 'submitted' && $row->task_id !== null))) {
            ProviderPurchase::query()->whereKey($row->id)->increment('reuses');

            return $row;
        }
        if ($row !== null && $row->status !== 'failed') {
            // Sent, or about to be, with no answer on record: it may have been charged.
            throw new ProfileOptimizationException('provider_held', 'This request is held until it is reconciled with the provider.');
        }
        if ($row !== null && $row->attempts >= (int) config('services.dataforseo.max_attempts', 3) && $row->updated_at->gt(now()->subDay())) {
            throw new ProfileOptimizationException('provider_attempts_exhausted', 'This request has failed too often today and is not sent again.');
        }

        return $this->locked(function () use ($row, $key, $endpoint, $params, $estimate): ProviderPurchase {
            $this->assertWithinSafeguards($estimate);
            $values = ['status' => 'pending', 'estimated_usd' => $estimate, 'error' => null, 'reference' => $this->reference(),
                'business' => Context::get('provider_business'), 'project' => $this->project(), 'environment' => $this->environment()];

            $attempts = 1;
            if ($row !== null) {
                $current = ProviderPurchase::query()->whereKey($row->id)->lockForUpdate()->first();
                if ($current?->status !== 'failed' || $current->active_key === null) {
                    throw new ProfileOptimizationException('provider_held', 'This request is already being bought.');
                }
                // Each attempt is its own record, so an earlier charge and its date stay counted.
                $current->update(['active_key' => null]);
                $attempts = $current->attempts + 1;
            }
            try {
                return ProviderPurchase::query()->create($values + ['active_key' => $key, 'request_hash' => $key, 'endpoint' => $endpoint, 'params' => $params,
                    'period' => (string) Context::get('provider_period', ''), 'attempts' => $attempts]);
            } catch (UniqueConstraintViolationException) {
                throw new ProfileOptimizationException('provider_held', 'This request is already being bought.');
            }
        });
    }

    /**
     * One buyer at a time, held by the database itself, so two workers cannot both pass a
     * safeguard with the same money.
     *
     * @param  Closure(): ProviderPurchase  $work
     */
    private function locked(Closure $work): ProviderPurchase
    {
        $name = 'dataforseo-spend:'.DB::connection()->getDatabaseName();

        if ((int) DB::selectOne('select get_lock(?, 30) as held', [$name])->held !== 1) {
            throw new ProfileOptimizationException('provider_held', 'Another purchase is still being recorded.');
        }
        try {
            return DB::transaction($work);
        } finally {
            DB::selectOne('select release_lock(?)', [$name]);
        }
    }

    public function submitted(ProviderPurchase $row, string $taskId, ?float $cost): void
    {
        $row->update(['status' => 'submitted', 'task_id' => $taskId, 'cost_usd' => $cost]);
    }

    /**
     * @param  array<int, mixed>  $items
     * @param  ?array<string, mixed>  $envelope  the provider's complete answer, when it is to be kept
     */
    public function completed(ProviderPurchase $row, array $items, ?float $cost, ?string $taskId = null, ?array $envelope = null, array $meta = []): void
    {
        // The request echo carries our internal spend tag, which is not part of the answer.
        foreach (array_keys((array) ($envelope['tasks'] ?? [])) as $index) {
            unset($envelope['tasks'][$index]['data']['tag']);
        }
        $meta = array_intersect_key($meta, array_flip(['duration_ms', 'country_code', 'language_code']));
        $row->update(['status' => 'completed', 'result' => ProviderPurchase::pack($envelope ?? $items), 'cost_usd' => $cost ?? $row->cost_usd, 'task_id' => $taskId ?: $row->task_id,
            'fetched_at' => now(), 'valid_until' => now()->addDays($this->reuseDays($row->endpoint)),
            'returned_records' => count($items), ...$meta]);
    }

    /** The provider answered and said no. A charge already on record is never lowered. */
    public function failed(ProviderPurchase $row, string $reason, ?float $cost = 0.0, ?int $providerStatus = null, ?string $providerMessage = null): void
    {
        $row->update([
            'status' => 'failed',
            'cost_usd' => max((float) $row->cost_usd, (float) $cost),
            'error' => mb_substr($reason, 0, 300),
            'provider_status_code' => $providerStatus,
            'provider_status_message' => $providerMessage === null ? null : mb_substr($providerMessage, 0, 300),
        ]);
    }

    /**
     * A paid task the provider never finishes. Its charge stays on record and it is not bought
     * again in this period; whatever waited for it goes on without it.
     */
    public function abandonIfStale(ProviderPurchase $row): bool
    {
        if ($row->created_at->gt(now()->subMinutes((int) config('services.dataforseo.abandon_after_minutes', 60)))) {
            return false;
        }
        $row->update(['status' => 'abandoned', 'error' => 'The provider did not finish this task.']);
        Log::critical('DataForSEO task abandoned after waiting too long.', ['purchase' => $row->id]);

        return true;
    }

    /** No usable answer: the provider may or may not have charged. */
    public function ambiguous(ProviderPurchase $row, string $reason, ?int $providerStatus = null, ?string $providerMessage = null): void
    {
        $row->update([
            'status' => 'ambiguous',
            'error' => mb_substr($reason, 0, 300),
            'provider_status_code' => $providerStatus,
            'provider_status_message' => $providerMessage === null ? null : mb_substr($providerMessage, 0, 300),
        ]);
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
            ->where('valid_until', '>', now())->whereNotNull('result')->latest('fetched_at')->cursor();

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

    public function project(): string
    {
        return (string) config('services.dataforseo.project', 'greplio');
    }

    /** Blank when unstated; nothing is bought then. */
    public function environment(): string
    {
        return (string) config('services.dataforseo.environment');
    }

    /** Purchases of an approved run carry its name, so its combined ceiling can be counted. */
    public function reference(): ?string
    {
        $reference = Context::get('provider_reference');
        $execution = (string) config('services.dataforseo.execution');

        return $execution === '' ? $reference : $execution.':'.($reference ?? '-');
    }

    /** An approved run asks for a fresh measurement rather than the last cached answer. */
    public function fresh(): bool
    {
        return (bool) Context::get('provider_fresh');
    }

    /** Sent to the provider with the request, so a shared account can be attributed. */
    public function tag(): string
    {
        return mb_substr($this->project().':'.$this->environment().':'.($this->reference() ?? '-'), 0, 255);
    }

    private function assertWithinSafeguards(float $estimate): void
    {
        $spent = fn ($query): float => (float) $query->sum(DB::raw('coalesce(cost_usd, estimated_usd)'));
        $limits = ['daily' => [(float) config('services.dataforseo.daily_cap_usd', 10), fn () => ProviderPurchase::query()->where('created_at', '>=', now()->startOfDay())]];

        if (($reference = $this->reference()) !== null) {
            $limits['job'] = [(float) config('services.dataforseo.job_cap_usd', 4), fn () => ProviderPurchase::query()->where('reference', $reference)->where('created_at', '>=', now()->startOfDay())];
        }
        if (($execution = (string) config('services.dataforseo.execution')) !== '') {
            // No date window: the approval is for the whole run, however long or often it is run.
            $limits['execution'] = [(float) config('services.dataforseo.execution_cap_usd'), fn () => ProviderPurchase::query()->where('reference', 'like', $execution.':%')];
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
