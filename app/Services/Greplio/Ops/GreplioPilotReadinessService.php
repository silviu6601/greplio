<?php

namespace App\Services\Greplio\Ops;

use App\Constants\LocationStatus;
use App\Models\AlertNotificationPreference;
use App\Models\BusinessProfileSnapshot;
use App\Models\GreplioAlert;
use App\Models\Location;
use App\Models\LocationSocialDestination;
use App\Models\PaymentProvider;
use App\Models\Plan;
use App\Models\Review;
use App\Models\ReviewReplyDraft;
use App\Models\ReviewRequestSendingSetting;
use App\Models\ReviewSyncRun;
use App\Models\Tenant;
use App\Models\WeeklyReport;
use App\Services\Greplio\Reports\GreplioExecutiveBusinessReviewService;
use App\Services\Greplio\ReviewRequestSendingReadinessService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Step 44 — the paid-pilot readiness certificate.
 *
 * One read-only assessment of everything that must be true before a customer is
 * invoiced for the $999 pilot. Every line resolves to persisted or current
 * runtime truth; nothing here calls a provider or writes data.
 */
class GreplioPilotReadinessService
{
    public const READY = 'READY';

    public const NEEDS_ACTION = 'NEEDS_ACTION';

    public const BLOCKED = 'BLOCKED';

    public const REVIEW_SYNC_MAX_HOURS = 30;

    public function __construct(
        private readonly GreplioBackupService $backups,
        private readonly GreplioDeliveryHealthService $delivery,
        private readonly GreplioExecutiveBusinessReviewService $executiveReviews,
        private readonly ReviewRequestSendingReadinessService $reviewRequests,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function certificate(Tenant $tenant): array
    {
        $locations = $this->locations($tenant);
        $failed = $this->failedJobs($tenant->id);
        $disk = $this->disk();
        $executive = $this->executiveReviews->currentReview($tenant, GreplioExecutiveBusinessReviewService::WINDOW_MONTH)
            ?? $this->executiveReviews->currentReview($tenant);

        $publishingReady = collect($locations)->where('can_reply', true)->count();
        $reviewRequestReady = collect($locations)->where('review_requests', self::READY)->count();
        $monitoringReady = collect($locations)->where('monitoring', true)->count();

        $sections = [
            'RUNTIME' => $this->runtime() + ['owner' => 'system'],
            'BILLING' => $this->billing() + ['owner' => 'system'],
            'BACKUP_LOCAL' => $this->backup() + ['owner' => 'system'],
            'BACKUP_OFFSITE' => $this->offsiteBackup() + ['owner' => 'operator'],
            'SCHEDULER' => $this->scheduler() + ['owner' => 'system'],
            'HORIZON' => $this->horizon() + ['owner' => 'system'],
            'MONITORING' => ($monitoringReady > 0 && $monitoringReady === count($locations)
                ? $this->ready(sprintf('%d/%d locations have fresh review + profile data', $monitoringReady, count($locations)))
                : $this->needsAction(sprintf('%d/%d locations have fresh review + profile data', $monitoringReady, count($locations)))) + ['owner' => 'system'],
            'GOOGLE_PUBLISHING' => ($publishingReady > 0
                ? ($publishingReady === count($locations)
                    ? $this->ready(sprintf('%d/%d locations are connected for publishing', $publishingReady, count($locations)))
                    : $this->needsAction(sprintf('%d/%d locations are connected for publishing; the rest stay monitored-only', $publishingReady, count($locations))))
                : $this->blocked('No location is connected for publishing; Greplio can monitor and prepare but not publish for this customer yet')) + ['owner' => 'customer'],
            'EMAIL' => $this->email() + ['owner' => 'system'],
            'REVIEW_REQUESTS' => ($reviewRequestReady > 0
                ? ($reviewRequestReady === count($locations)
                    ? $this->ready(sprintf('%d/%d locations are ready to send review requests', $reviewRequestReady, count($locations)))
                    : $this->needsAction(sprintf('%d/%d locations are ready to send review requests', $reviewRequestReady, count($locations))))
                : $this->needsAction('No location has review-request sending configured yet')) + ['owner' => 'system'],
            'FAILED_JOBS' => ($failed['recent'] > 0
                ? $this->needsAction(sprintf('%d failed job(s) total, %d in the last 7 days', $failed['total'], $failed['recent']))
                : $this->ready(sprintf('%d failed job(s) total, none in the last 7 days', $failed['total']))) + ['owner' => 'system'],
            'DISK' => ($disk['free_percent'] >= 15
                ? $this->ready(sprintf('%d%% free (%s)%s', $disk['free_percent'], $this->humanBytes($disk['free_bytes']), $this->largestDiskConsumerNote()))
                : $this->blocked(sprintf('only %d%% free (%s free)%s', $disk['free_percent'], $this->humanBytes($disk['free_bytes']), $this->largestDiskConsumerNote()))) + ['owner' => 'system'],
            'FIRST_VALUE' => $this->firstValue($tenant, $locations) + ['owner' => 'system'],
            'EXECUTIVE_REPORT' => ($executive instanceof WeeklyReport
                ? $this->ready('Executive Business Review #'.$executive->id.' covers '.$executive->period_start.' – '.$executive->period_end)
                : $this->needsAction('No Executive Business Review generated yet')) + ['owner' => 'system'],
        ];

        $blocked = collect($sections)->where('status', self::BLOCKED);
        $needs = collect($sections)->where('status', self::NEEDS_ACTION);
        $systemIssues = collect($sections)->filter(fn (array $row): bool => ($row['owner'] ?? 'system') === 'system' && $row['status'] !== self::READY);
        $customerIssues = collect($sections)->filter(fn (array $row): bool => ($row['owner'] ?? 'system') === 'customer' && $row['status'] !== self::READY);
        $operatorIssues = collect($sections)->filter(fn (array $row): bool => ($row['owner'] ?? 'system') === 'operator' && $row['status'] !== self::READY);

        return [
            'tenant_id' => (int) $tenant->id,
            'tenant_uuid' => (string) $tenant->uuid,
            'tenant_name' => (string) $tenant->name,
            'generated_at' => now()->toIso8601String(),
            'overall' => $blocked->isNotEmpty() ? self::BLOCKED : ($needs->isNotEmpty() ? self::NEEDS_ACTION : self::READY),
            'system_pilot_ready' => $systemIssues->isEmpty(),
            'sections' => $sections,
            'locations' => $locations,
            'blockers' => $blocked->map(fn (array $row, string $key): string => $key.': '.$row['reason'])->values()->all(),
            'actions_required' => $needs->map(fn (array $row, string $key): string => $key.': '.$row['reason'])->values()->all(),
            'customer_actions_remaining' => $customerIssues->map(fn (array $row, string $key): string => $key.': '.$row['reason'])->values()->all(),
            'operator_actions_remaining' => $operatorIssues->map(fn (array $row, string $key): string => $key.': '.$row['reason'])->values()->all(),
            'diagnostics' => [
                'scheduler_commands' => $this->schedulerCommandCount(),
                'notification_preferences' => AlertNotificationPreference::query()->where('tenant_id', $tenant->id)->count(),
                'open_alerts' => GreplioAlert::query()->where('tenant_id', $tenant->id)->where('status', 'pending')->count(),
                'failed_jobs_total' => $failed['total'],
            ],
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function locations(Tenant $tenant): array
    {
        $locations = Location::query()
            ->where('tenant_id', $tenant->id)
            ->where('status', LocationStatus::ACTIVE)
            ->orderBy('name')
            ->get();

        $syncCutoff = now()->subHours(self::REVIEW_SYNC_MAX_HOURS);

        return $locations->map(function (Location $location) use ($tenant, $syncCutoff): array {
            $lastSync = ReviewSyncRun::query()
                ->where('location_id', $location->id)
                ->where('status', 'completed')
                ->latest('finished_at')
                ->value('finished_at');
            $snapshot = BusinessProfileSnapshot::query()
                ->where('location_id', $location->id)
                ->latest('synced_at')
                ->first();
            $destination = LocationSocialDestination::query()
                ->where('location_id', $location->id)
                ->where('status', 'verified')
                ->first();

            $settings = Schema::hasTable('review_request_sending_settings')
                ? ReviewRequestSendingSetting::query()->where('tenant_id', $tenant->id)->first()
                : null;

            $reviewRequestCheck = $this->reviewRequestState($settings);

            return [
                'location_id' => (int) $location->id,
                'location' => (string) $location->name,
                'monitoring' => $lastSync !== null && $snapshot?->synced_at !== null
                    && now()->parse((string) $lastSync)->greaterThanOrEqualTo($syncCutoff),
                'last_review_sync' => $lastSync !== null ? (string) $lastSync : null,
                'profile_data' => $snapshot?->synced_at !== null ? (string) $snapshot->synced_at : null,
                'reply_drafts' => ReviewReplyDraft::query()->where('location_id', $location->id)->count(),
                'reviews' => Review::query()->where('location_id', $location->id)->count(),
                'google_publishing' => $destination !== null ? 'CONNECTED' : 'MONITORED_ONLY',
                'destination_state' => $destination !== null ? 'verified' : 'missing',
                'can_reply' => $destination !== null,
                'can_post' => $destination !== null,
                'review_requests' => $reviewRequestCheck['status'],
                'review_request_reason' => $reviewRequestCheck['reason'],
                'notifications' => AlertNotificationPreference::query()->where('tenant_id', $tenant->id)->exists() ? 'configured' : 'defaults',
                'blocker' => $destination === null
                    ? 'Customer has not connected this location for publishing (monitoring and preparation still work)'
                    : null,
            ];
        })->all();
    }

    /**
     * @return array{status: string, reason: string}
     */
    private function runtime(): array
    {
        $env = (string) config('app.env');
        $debug = (bool) config('app.debug');

        if ($env === 'production' && ! $debug) {
            return $this->ready('APP_ENV=production, APP_DEBUG=false');
        }

        return $this->blocked(sprintf('APP_ENV=%s, APP_DEBUG=%s — customer-facing runtime is not production-safe', $env, $debug ? 'true' : 'false'));
    }

    /**
     * Step 44A — billing truth: LemonSqueezy is the canonical provider and the
     * catalogue must expose a price-level provider mapping per plan.
     *
     * @return array{status: string, reason: string}
     */
    private function billing(): array
    {
        $provider = PaymentProvider::query()->where('slug', 'lemon-squeezy')->first();
        $configured = $provider !== null && (bool) $provider->is_active && filled(config('services.lemon-squeezy.api_key'));

        $plans = Plan::query()->where('is_active', true)->with('prices')->get();
        $mapped = $plans->filter(fn ($plan): bool => $plan->prices->contains(
            fn ($price): bool => $price->planPricePaymentProviderData()
                ->where('payment_provider_id', $provider?->id)
                ->whereNotNull('payment_provider_price_id')
                ->exists(),
        ));

        if (! $configured) {
            return $this->needsAction('Lemon Squeezy provider is not active/configured');
        }

        if ($plans->isEmpty() || $mapped->count() !== $plans->count()) {
            return $this->needsAction(sprintf('%d/%d active plans have a Lemon Squeezy price mapping', $mapped->count(), $plans->count()));
        }

        $prices = $plans->map(fn ($plan): string => $plan->name.' $'.number_format(((int) $plan->prices->first()->price) / 100, 0))->implode(', ');

        return $this->ready('Lemon Squeezy checkout active; canonical prices: '.$prices);
    }

    /**
     * Step 44A — the second copy of the backup.
     *
     * @return array{status: string, reason: string}
     */
    private function offsiteBackup(): array
    {
        $health = $this->backups->health();
        $remote = $health['remote'];

        if (! $remote['configured']) {
            return $this->needsAction('off-host destination not configured — set GREPLIO_BACKUP_REMOTE_PATH to a mounted off-host directory (or an s3://bucket/prefix with the s3 driver installed)');
        }

        if ($health['remote_destination_configured'] && ($remote['status'] ?? null) === 'ready') {
            return $this->ready(sprintf(
                'off-host copy verified at %s (%s, checksum %s)',
                (string) $remote['destination'],
                $remote['bytes'] !== null ? $this->humanBytes((int) $remote['bytes']) : 'size n/a',
                $remote['checksum_match'] === true ? 'match' : 'size-only',
            ));
        }

        return $this->needsAction('off-host copy status: '.($remote['status'] ?? 'never_run').' — '.($remote['detail'] ?? 'no detail'));
    }

    /**
     * @return array{status: string, reason: string}
     */
    private function backup(): array
    {
        $health = $this->backups->health();
        $restore = $health['last_restore_test'];

        if (! $health['fresh']) {
            return $this->blocked($health['latest_at'] !== null
                ? 'newest backup is '.$health['age_hours'].'h old (limit '.GreplioBackupService::HEALTHY_MAX_AGE_HOURS.'h)'
                : 'no backup has been created yet');
        }

        if (! is_array($restore) || ($restore['ok'] ?? false) !== true) {
            return $this->needsAction('backup is fresh but no successful restore verification is recorded');
        }

        $remote = $health['remote_destination_configured'] ? 'off-host destination configured' : 'on-host only (no off-host destination configured)';

        return $this->ready(sprintf('%d backup set(s), newest %dh old, restore verified, %s', $health['backup_count'], $health['age_hours'], $remote));
    }

    /**
     * @return array{status: string, reason: string}
     */
    private function scheduler(): array
    {
        $log = storage_path('logs/scheduler.log');
        $age = is_file($log) ? (int) ((time() - (int) filemtime($log)) / 60) : null;

        if ($age !== null && $age <= 15) {
            return $this->ready('scheduler ran '.$age.' minute(s) ago ('.$this->schedulerCommandCount().' scheduled entries)');
        }

        return $this->needsAction($age !== null
            ? 'scheduler log last changed '.$age.' minute(s) ago'
            : 'scheduler log not found');
    }

    /**
     * @return array{status: string, reason: string}
     */
    private function horizon(): array
    {
        try {
            $result = Process::timeout(30)->run([PHP_BINARY, 'artisan', 'horizon:status']);
            $output = trim($result->output());
            $ok = $result->successful() && ! str_contains($output, 'inactive');

            return $ok ? $this->ready('Horizon is running') : $this->blocked('Horizon status: '.mb_substr($output, 0, 80));
        } catch (Throwable $exception) {
            return $this->blocked('Horizon check failed: '.$exception::class);
        }
    }

    /**
     * @return array{status: string, reason: string}
     */
    private function email(): array
    {
        $health = $this->delivery->health();

        if (! $health['transport_configured'] || ! $health['transport_reachable']) {
            return $this->blocked('mail transport unreachable: '.$health['transport_detail']);
        }

        return $this->ready(sprintf(
            '%s transport reachable; last successful email delivery: %s; in-app deliveries (7d): %d',
            $health['mailer'],
            $health['last_successful_delivery'] ?? 'never',
            $health['in_app_deliveries_7d'],
        ));
    }

    /**
     * @param  array<int, array<string, mixed>>  $locations
     * @return array{status: string, reason: string}
     */
    private function firstValue(Tenant $tenant, array $locations): array
    {
        $evidence = Review::query()->where('tenant_id', $tenant->id)->count()
            + BusinessProfileSnapshot::query()->where('tenant_id', $tenant->id)->count()
            + ReviewReplyDraft::query()->where('tenant_id', $tenant->id)->count();

        if ($evidence === 0) {
            return $this->needsAction('no persisted first-value evidence yet (reviews, profile facts or prepared work)');
        }

        return $this->ready(sprintf('%d persisted evidence row(s) across %d location(s)', $evidence, count($locations)));
    }

    /**
     * @return array{total: int, recent: int}
     */
    private function failedJobs(int $tenantId): array
    {
        if (! Schema::hasTable('failed_jobs')) {
            return ['total' => 0, 'recent' => 0];
        }

        return [
            'total' => (int) DB::table('failed_jobs')->count(),
            'recent' => (int) DB::table('failed_jobs')->where('failed_at', '>=', now()->subDays(7))->count(),
        ];
    }

    /**
     * @return array{free_bytes: int, total_bytes: int, free_percent: int}
     */
    private function disk(): array
    {
        $free = (int) @disk_free_space(storage_path());
        $total = (int) @disk_total_space(storage_path());

        return [
            'free_bytes' => $free,
            'total_bytes' => $total,
            'free_percent' => $total > 0 ? (int) round(($free / $total) * 100) : 0,
        ];
    }

    /**
     * Step 46 — name the largest known disk consumer so the DISK row always
     * explains what actually grew (database binary logs, backups, logs, app
     * storage) instead of only reporting a percentage. Best-effort and bounded.
     */
    private function largestDiskConsumerNote(): string
    {
        $candidates = [
            '/var/lib/mysql' => __('database binary logs / data'),
            '/root/backups' => __('local backups'),
            '/var/log' => __('system logs'),
            storage_path() => __('app storage / logs'),
        ];

        $largestPath = null;
        $largestBytes = 0;
        $largestLabel = null;

        foreach ($candidates as $path => $label) {
            if (! is_dir($path)) {
                continue;
            }

            try {
                $result = Process::timeout(15)->run(['du', '-xsk', (string) $path]);
                $bytes = (int) explode("\t", trim($result->output()))[0] * 1024;
            } catch (Throwable) {
                continue;
            }

            if ($bytes > $largestBytes) {
                $largestBytes = $bytes;
                $largestPath = (string) $path;
                $largestLabel = (string) $label;
            }
        }

        if ($largestPath === null) {
            return '';
        }

        return sprintf(' · largest: %s (%s, %s)', $largestLabel, $largestPath, $this->humanBytes($largestBytes));
    }

    private function schedulerCommandCount(): int
    {
        try {
            $result = Process::timeout(30)->run([PHP_BINARY, 'artisan', 'schedule:list']);

            return max(0, substr_count($result->output(), 'php artisan'));
        } catch (Throwable) {
            return 0;
        }
    }

    /**
     * @return array{status: string, reason: string}
     */
    private function reviewRequestState(?ReviewRequestSendingSetting $settings): array
    {
        if ($settings === null) {
            return ['status' => self::NEEDS_ACTION, 'reason' => 'no sending settings configured for this tenant/location'];
        }

        $channels = array_filter([
            $settings->email_enabled ? 'email' : null,
            $settings->sms_enabled ? 'sms' : null,
        ]);

        if ($channels === []) {
            return ['status' => self::NEEDS_ACTION, 'reason' => 'sending settings exist but every channel is off'];
        }

        return ['status' => self::READY, 'reason' => 'enabled channel(s): '.implode(' + ', $channels)];
    }

    /**
     * @return array{status: string, reason: string}
     */
    private function ready(string $reason): array
    {
        return ['status' => self::READY, 'reason' => $reason];
    }

    /**
     * @return array{status: string, reason: string}
     */
    private function needsAction(string $reason): array
    {
        return ['status' => self::NEEDS_ACTION, 'reason' => $reason];
    }

    /**
     * @return array{status: string, reason: string}
     */
    private function blocked(string $reason): array
    {
        return ['status' => self::BLOCKED, 'reason' => $reason];
    }

    private function humanBytes(int $bytes): string
    {
        return $bytes >= 1073741824
            ? number_format($bytes / 1073741824, 1).' GB'
            : number_format($bytes / 1048576, 0).' MB';
    }
}
