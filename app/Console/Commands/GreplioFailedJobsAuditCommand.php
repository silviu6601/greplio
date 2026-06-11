<?php

namespace App\Console\Commands;

use App\Models\BusinessProfileSyncRun;
use App\Models\LocationSeoProviderTask;
use App\Models\ReviewSyncRun;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

#[Signature('greplio:failed-jobs-audit {--json : Emit machine-readable JSON} {--include-seo-data : Include DataForSEO/SEO persistence status counts}')]
#[Description('Print a sanitized Greplio failed job and DataForSEO/SEO task summary.')]
class GreplioFailedJobsAuditCommand extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $payload = [
            'failed_jobs' => $this->failedJobsSummary(),
            'dataforseo_provider_tasks' => $this->providerTaskSummary(),
            'latest_provider_errors' => $this->latestProviderErrors(),
        ];

        if ((bool) $this->option('include-seo-data')) {
            $payload['seo_data'] = $this->seoDataSummary();
        }

        if ((bool) $this->option('json')) {
            $this->line(json_encode($payload, JSON_PRETTY_PRINT));

            return self::SUCCESS;
        }

        $this->table(['Metric', 'Value'], [
            ['failed_jobs_total', $payload['failed_jobs']['total']],
            ['failed_jobs_dataforseo_or_seo', $payload['failed_jobs']['dataforseo_or_seo']],
            ['provider_tasks_pending', $payload['dataforseo_provider_tasks']['pending']],
            ['provider_tasks_failed', $payload['dataforseo_provider_tasks']['failed']],
            ['provider_tasks_completed', $payload['dataforseo_provider_tasks']['completed']],
        ]);

        if (isset($payload['seo_data'])) {
            $this->table(['SEO/DataForSEO metric', 'Value'], [
                ['review_sync_latest_status', $payload['seo_data']['latest_runs']['review_sync']['status'] ?? 'none'],
                ['business_profile_latest_status', $payload['seo_data']['latest_runs']['business_profile']['status'] ?? 'none'],
                ['stale_pending_tasks', $payload['seo_data']['stale_pending_tasks']],
                ['failed_provider_calls', $payload['seo_data']['failed_provider_calls']],
            ]);
        }

        return self::SUCCESS;
    }

    /**
     * @return array{total:int, dataforseo_or_seo:int}
     */
    private function failedJobsSummary(): array
    {
        if (! Schema::hasTable('failed_jobs')) {
            return ['total' => 0, 'dataforseo_or_seo' => 0];
        }

        return [
            'total' => DB::table('failed_jobs')->count(),
            'dataforseo_or_seo' => DB::table('failed_jobs')
                ->where(function ($query): void {
                    $query->where('queue', 'dataforseo')
                        ->orWhere('queue', 'seo')
                        ->orWhere('payload', 'like', '%DataForSeo%')
                        ->orWhere('payload', 'like', '%LocationSeo%');
                })
                ->count(),
        ];
    }

    /**
     * @return array{pending:int, failed:int, completed:int}
     */
    private function providerTaskSummary(): array
    {
        return [
            'pending' => LocationSeoProviderTask::query()->where('provider', 'dataforseo')->where('status', 'pending')->count(),
            'failed' => LocationSeoProviderTask::query()->where('provider', 'dataforseo')->where('status', 'failed')->count(),
            'completed' => LocationSeoProviderTask::query()->where('provider', 'dataforseo')->where('status', 'completed')->count(),
        ];
    }

    /**
     * @return array<int, array{source:string, id:int, tenant_id:int|null, location_id:int|null, error_message:string|null}>
     */
    private function latestProviderErrors(): array
    {
        return collect([
            ...ReviewSyncRun::query()
                ->where('provider_slug', 'dataforseo')
                ->whereNotNull('error_message')
                ->latest('updated_at')
                ->limit(3)
                ->get()
                ->map(fn (ReviewSyncRun $run): array => [
                    'source' => 'review_sync',
                    'id' => $run->id,
                    'tenant_id' => $run->tenant_id,
                    'location_id' => $run->location_id,
                    'error_message' => $this->sanitize((string) $run->error_message),
                ])
                ->all(),
            ...BusinessProfileSyncRun::query()
                ->where('provider_slug', 'dataforseo')
                ->whereNotNull('error_message')
                ->latest('updated_at')
                ->limit(3)
                ->get()
                ->map(fn (BusinessProfileSyncRun $run): array => [
                    'source' => 'business_profile_sync',
                    'id' => $run->id,
                    'tenant_id' => $run->tenant_id,
                    'location_id' => $run->location_id,
                    'error_message' => $this->sanitize((string) $run->error_message),
                ])
                ->all(),
        ])->values()->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function seoDataSummary(): array
    {
        return [
            'live_check_recent_status' => [
                'review_sync_runs' => ReviewSyncRun::query()->where('provider_slug', 'dataforseo')->where('metadata->options->trigger', 'greplio_dataforseo_live_check')->latest('updated_at')->limit(5)->pluck('status')->all(),
                'business_profile_sync_runs' => BusinessProfileSyncRun::query()->where('provider_slug', 'dataforseo')->where('metadata->options->trigger', 'greplio_dataforseo_live_check')->latest('updated_at')->limit(5)->pluck('status')->all(),
            ],
            'latest_runs' => [
                'review_sync' => $this->latestRun(ReviewSyncRun::query()->where('provider_slug', 'dataforseo')),
                'business_profile' => $this->latestRun(BusinessProfileSyncRun::query()->where('provider_slug', 'dataforseo')),
            ],
            'stale_pending_tasks' => LocationSeoProviderTask::query()
                ->where('provider', 'dataforseo')
                ->where('status', 'pending')
                ->where('updated_at', '<', now()->subMinutes(30))
                ->count(),
            'failed_provider_calls' => ReviewSyncRun::query()->where('provider_slug', 'dataforseo')->where('status', 'failed')->count()
                + BusinessProfileSyncRun::query()->where('provider_slug', 'dataforseo')->where('status', 'failed')->count()
                + LocationSeoProviderTask::query()->where('provider', 'dataforseo')->where('status', 'failed')->count(),
            'latest_provider_errors' => $this->latestProviderErrors(),
            'tables_affected_counts' => [
                'review_sync_runs' => ReviewSyncRun::query()->where('provider_slug', 'dataforseo')->count(),
                'business_profile_sync_runs' => BusinessProfileSyncRun::query()->where('provider_slug', 'dataforseo')->count(),
                'location_seo_provider_tasks' => LocationSeoProviderTask::query()->where('provider', 'dataforseo')->count(),
            ],
        ];
    }

    /**
     * @param  Builder<Model>  $query
     * @return array{id:int|null, tenant_id:int|null, location_id:int|null, status:string|null, error_message:string|null}
     */
    private function latestRun($query): array
    {
        $run = $query->latest('updated_at')->first();

        if ($run === null) {
            return [
                'id' => null,
                'tenant_id' => null,
                'location_id' => null,
                'status' => null,
                'error_message' => null,
            ];
        }

        return [
            'id' => $run->id,
            'tenant_id' => $run->tenant_id,
            'location_id' => $run->location_id,
            'status' => $run->status,
            'error_message' => $run->error_message === null ? null : $this->sanitize((string) $run->error_message),
        ];
    }

    private function sanitize(string $message): string
    {
        foreach (collect(Arr::dot(config('services')))->filter(fn (mixed $value, string $key): bool => is_string($value) && filled($value) && str($key)->contains(['key', 'secret', 'password', 'token', 'login'])) as $secret) {
            $message = str_replace((string) $secret, '[redacted]', $message);
        }

        return str($message)->limit(220, '')->toString();
    }
}
