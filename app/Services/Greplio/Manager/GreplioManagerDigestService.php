<?php

namespace App\Services\Greplio\Manager;

use App\Constants\GreplioAlertType;
use App\Models\ManagerDigest;
use App\Models\ManagerRun;
use App\Models\Tenant;
use App\Services\Greplio\GreplioAlertService;
use Illuminate\Support\Collection;

/**
 * Step 42 — the deterministic manager digest.
 *
 * No AI is involved: the digest is composed from the canonical briefing counters
 * and the factual work log. One logical digest per tenant + window + material
 * item set, delivered through the existing alert/notification stack, so no
 * second mail or notification system is created.
 */
class GreplioManagerDigestService
{
    public const PERIOD_KEY = 'manager-window:7d';

    public function __construct(
        private readonly GreplioManagerWorkLog $workLog,
    ) {}

    /**
     * @param  array<string, mixed>  $brief
     */
    public function recordFor(
        Tenant $tenant,
        ?ManagerRun $run,
        array $brief,
        bool $deliver,
    ): ?ManagerDigest {
        // Noise suppression: only monitoring/handled work never produces a digest.
        if ($this->materialItems($brief) === []) {
            return null;
        }

        $body = $this->body($tenant, $brief);
        $fingerprint = hash('sha256', json_encode($body, JSON_UNESCAPED_UNICODE));

        $existing = ManagerDigest::query()
            ->where('tenant_id', $tenant->id)
            ->where('period_key', self::PERIOD_KEY)
            ->where('material_fingerprint', $fingerprint)
            ->first();

        if ($existing instanceof ManagerDigest) {
            return $existing;
        }

        $digest = ManagerDigest::query()->create([
            'tenant_id' => $tenant->id,
            'manager_run_id' => $run?->id,
            'period_key' => self::PERIOD_KEY,
            'material_fingerprint' => $fingerprint,
            'needs_you_count' => count($body['needs_you']),
            'ready_for_you_count' => count($body['ready_for_you']),
            'handled_count' => count($body['handled']),
            'body' => $body,
            'notification_created' => false,
        ]);

        if ($deliver && ! (bool) $tenant->is_demo) {
            $this->deliver($tenant, $digest, $fingerprint);
        }

        return $digest;
    }

    /**
     * @param  array<string, mixed>  $brief
     * @return array<int, string>
     */
    private function materialItems(array $brief): array
    {
        $items = [];

        foreach (['needs_you', 'ready_for_you'] as $key) {
            foreach (($brief[$key] ?? []) as $item) {
                $items[] = $key.':'.(string) ($item['title'] ?? '');
            }
        }

        return $items;
    }

    /**
     * @param  array<string, mixed>  $brief
     * @return array<string, mixed>
     */
    private function body(Tenant $tenant, array $brief): array
    {
        $activity = $this->workLog->recentForTenant($tenant, now()->subDays(7));

        return [
            'checked_locations' => (int) ($brief['header']['locations'] ?? 0),
            'needs_you' => $this->labels($brief['needs_you'] ?? []),
            'ready_for_you' => $this->labels($brief['ready_for_you'] ?? []),
            'handled' => $activity
                ->where('safe_internal_work', true)
                ->pluck('display_summary')
                ->unique()
                ->take(8)
                ->values()
                ->all(),
        ];
    }

    /**
     * @param  Collection<int, array<string, mixed>>|array<int, array<string, mixed>>  $items
     * @return array<int, string>
     */
    private function labels(Collection|array $items): array
    {
        return collect($items)
            ->pluck('title')
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    private function deliver(Tenant $tenant, ManagerDigest $digest, string $fingerprint): void
    {
        // Reuses the existing alert + preference/routing stack; the stable alert
        // key is the second line of digest dedupe defence.
        $alert = app(GreplioAlertService::class)->createAlert(
            $tenant,
            null,
            GreplioAlertType::WEEKLY_REPORT,
            'manager-digest:'.$tenant->id.':'.self::PERIOD_KEY.':'.$fingerprint,
            [
                'title' => __('Your Greplio manager update'),
                'message' => $this->summaryLine($digest),
                'metadata' => [
                    'manager_digest_id' => (int) $digest->id,
                    'period_key' => self::PERIOD_KEY,
                    'material_fingerprint' => $fingerprint,
                ],
            ],
        );

        if ($alert->wasRecentlyCreated) {
            $digest->forceFill(['notification_created' => true])->save();
        }
    }

    private function summaryLine(ManagerDigest $digest): string
    {
        return __(':needs_you need you · :ready_for_you ready for you · :handled handled', [
            'needs_you' => $digest->needs_you_count,
            'ready_for_you' => $digest->ready_for_you_count,
            'handled' => $digest->handled_count,
        ]);
    }
}
