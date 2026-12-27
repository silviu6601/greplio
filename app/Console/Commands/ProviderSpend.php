<?php

namespace App\Console\Commands;

use App\Models\ProviderPurchase;
use App\Services\DataForSeo\DataForSeoClient;
use App\Services\DataForSeo\PurchaseLedger;
use App\Services\Prospects\ProspectSettingsService;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Throwable;

class ProviderSpend extends Command
{
    protected $signature = 'dataforseo:spend {--reconcile : Settle held requests against the provider history}';

    protected $description = 'Report provider spending, raise alerts and reconcile unanswered requests. Buys nothing.';

    public function handle(DataForSeoClient $client, PurchaseLedger $ledger): int
    {
        if (! $client->isConfigured()) {
            $this->warn('Provider credentials are missing.');

            return self::SUCCESS;
        }
        $recorded = Schema::hasTable('provider_purchases');
        if ($recorded) {
            $this->purge();
        }
        if ($recorded && $this->option('reconcile')) {
            $this->reconcile($client);
        }
        try {
            $balance = (float) data_get($client->account(), 'money.balance');
            $this->line(sprintf('Balance: %.4f USD', $balance));
            if ($balance < (float) config('services.dataforseo.alert_balance_usd')) {
                $this->alarm('DataForSEO balance is low.', ['balance_usd' => $balance]);
            }
        } catch (Throwable $e) {
            $this->warn('Balance could not be read.');
        }
        if (! $recorded) {
            $this->warn('The purchase record table has not been created; purchases are not recorded.');

            return self::SUCCESS;
        }
        $today = (float) ProviderPurchase::query()->where('created_at', '>=', now()->startOfDay())->sum(DB::raw('coalesce(cost_usd, estimated_usd)'));
        $this->line(sprintf('Spent or held today (%s): %.4f USD', $ledger->environment(), $today));
        if ($today > (float) config('services.dataforseo.alert_daily_usd')) {
            $this->alarm('DataForSEO spending today is unusually high.', ['today_usd' => $today]);
        }
        if (($retried = ProviderPurchase::query()->where('attempts', '>=', 3)->where('updated_at', '>=', now()->subDay())->count()) > 0) {
            $this->alarm('DataForSEO requests are failing repeatedly.', ['requests' => $retried]);
        }
        $this->line(sprintf('Requests answered from the record in the last 30 days: %d', ProviderPurchase::query()->where('created_at', '>=', now()->subDays(30))->sum('reuses')));
        $twice = ProviderPurchase::query()->where('created_at', '>=', now()->subDay())->where('status', 'completed')->select('request_hash')->groupBy('request_hash')->havingRaw('count(*) > 1')->get()->count();
        if ($twice > 0) {
            $this->alarm('DataForSEO bought the same request more than once in a day.', ['requests' => $twice]);
        }
        if (($held = $this->held()->count()) > 0) {
            $this->alarm('DataForSEO requests are waiting for reconciliation.', ['requests' => $held]);
        }

        return self::SUCCESS;
    }

    private function held(): Builder
    {
        return ProviderPurchase::query()->where(fn ($q) => $q->where('status', 'ambiguous')
            ->orWhere(fn ($q) => $q->where('status', 'pending')->where('updated_at', '<', now()->subMinutes(30))));
    }

    /** Answers are kept only as long as provider data may be held; what was paid stays on record. */
    private function purge(): void
    {
        $days = max(1, min(30, app(ProspectSettingsService::class)->retentionDays()));
        ProviderPurchase::query()->whereNotNull('result')->where('fetched_at', '<', now()->subDays($days))->update(['result' => null]);
    }

    /**
     * A task the provider holds is recovered by its identifier, or recorded as charged when its
     * answer cannot be read again. One the provider never saw may be sent again.
     */
    private function reconcile(DataForSeoClient $client): void
    {
        $claimed = ProviderPurchase::query()->whereNotNull('task_id')->pluck('task_id')->flip()->all();

        foreach ($this->held()->orderBy('id')->get() as $row) {
            // The provider's list lags behind its own charges, so absence proves nothing early on.
            if ($row->updated_at->gt(now()->subHours(6))) {
                $this->line("Request {$row->id}: too recent to judge; still held.");

                continue;
            }
            $api = explode('/', $row->endpoint)[1];
            try {
                $tasks = $client->history($api, $row->updated_at->copy()->subMinutes(2), $row->updated_at->copy()->addMinutes(10));
            } catch (Throwable $e) {
                $this->warn("Request {$row->id}: history could not be read; still held.");

                continue;
            }
            $match = collect($tasks)->first(fn (array $task): bool => ! isset($claimed[$task['id']]) && $this->same($row, $task));

            if ($match === null && count($tasks) >= 1000) {
                $this->warn("Request {$row->id}: the history page is full; still held.");

                continue;
            }
            if ($match === null) {
                $row->update(['status' => 'failed', 'cost_usd' => 0, 'reconciliation' => 'not_at_provider', 'error' => 'The provider has no record of it.']);
            } else {
                $claimed[$match['id']] = true;
                $queued = str_ends_with($row->endpoint, 'task_post');
                $row->update(['status' => $queued ? 'submitted' : 'failed', 'task_id' => $match['id'], 'cost_usd' => $match['cost'] ?? $row->estimated_usd,
                    'reconciliation' => $queued ? 'recovered' : 'charged_unreadable',
                    'error' => $queued ? null : 'Charged, and a live answer cannot be read again.']);
            }
            $this->line("Request {$row->id}: {$row->status}.");
        }
    }

    /** @param  array<string, mixed>  $task */
    private function same(ProviderPurchase $row, array $task): bool
    {
        $sent = (array) ($task['metadata'] ?? []);

        if (trim((string) ($task['url'] ?? ''), '/') !== $row->endpoint) {
            return false;
        }
        foreach (['keyword', 'keywords', 'location_coordinate', 'location_code', 'depth'] as $field) {
            if (isset($row->params[$field]) && ($sent[$field] ?? null) != $row->params[$field]) {
                return false;
            }
        }

        return true;
    }

    /** @param  array<string, mixed>  $context */
    private function alarm(string $message, array $context): void
    {
        Log::critical($message, $context);
        $this->error($message.' '.json_encode($context));

        $to = (string) config('services.dataforseo.alert_email');
        // One mail per kind of alert every six hours.
        if ($to !== '' && Cache::add('dataforseo:alerted:'.md5($message), true, now()->addHours(6))) {
            Mail::raw($message.' '.json_encode($context), fn ($mail) => $mail->to($to)->subject('Greplio provider spending alert'));
        }
    }
}
