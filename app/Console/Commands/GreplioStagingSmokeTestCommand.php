<?php

namespace App\Console\Commands;

use App\Filament\Dashboard\Pages\Overview;
use App\Filament\Dashboard\Resources\AlertNotificationDeliveries\AlertNotificationDeliveryResource;
use App\Filament\Dashboard\Resources\Locations\LocationResource;
use App\Filament\Dashboard\Resources\ReputationTasks\ReputationTaskResource;
use App\Filament\Dashboard\Resources\ReviewRequestAssets\ReviewRequestAssetResource;
use App\Filament\Dashboard\Resources\ReviewRequestCampaigns\ReviewRequestCampaignResource;
use App\Filament\Dashboard\Resources\Reviews\ReviewResource;
use App\Filament\Dashboard\Resources\WeeklyReports\WeeklyReportResource;
use App\Models\AlertNotificationDelivery;
use App\Models\Location;
use App\Models\ReputationTask;
use App\Models\Review;
use App\Models\ReviewRequestAsset;
use App\Models\ReviewRequestCampaign;
use App\Models\ReviewRequestSendingSetting;
use App\Models\Tenant;
use App\Models\WeeklyReportDelivery;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

#[Signature('greplio:staging-smoke-test {--tenant= : Tenant id, uuid, or domain to inspect} {--json : Emit machine-readable JSON} {--include-write-checks : Run optional safe write probes when available}')]
#[Description('Run read-only Greplio staging deploy smoke checks without sending external requests.')]
class GreplioStagingSmokeTestCommand extends Command
{
    /**
     * @var array<int, array{status:string, check:string, message:string, context:array<string, mixed>}>
     */
    private array $results = [];

    public function handle(): int
    {
        $tenant = $this->tenant();

        $this->checkDatabase();
        $this->checkAppConfig();
        $this->checkStorage();
        $this->checkConnections();
        $this->checkExternalServiceStatus($tenant);
        $this->checkCommands();
        $this->checkRoutes($tenant);
        $this->checkTenantData($tenant);
        $this->checkDocs();
        $this->checkOptionalWriteProbe();

        return $this->renderResults();
    }

    private function tenant(): ?Tenant
    {
        $identifier = $this->option('tenant');

        if (! filled($identifier)) {
            $this->warnCheck('tenant.selected', 'No tenant selected; tenant data counts will be skipped.');

            return null;
        }

        $tenant = Tenant::query()
            ->whereKey((string) $identifier)
            ->orWhere('uuid', (string) $identifier)
            ->orWhere('domain', (string) $identifier)
            ->first();

        if ($tenant === null) {
            $this->failCheck('tenant.selected', 'Selected tenant was not found.');

            return null;
        }

        $this->pass('tenant.selected', 'Selected tenant exists.', ['tenant_id' => $tenant->id]);

        return $tenant;
    }

    private function checkDatabase(): void
    {
        try {
            DB::connection()->getPdo();
            $this->pass('database.connection', 'Database connection works.');
        } catch (Throwable) {
            $this->failCheck('database.connection', 'Database connection failed.');
        }

        try {
            Schema::hasTable('migrations')
                ? $this->pass('database.migrations', 'Migrations table is accessible.')
                : $this->failCheck('database.migrations', 'Migrations table is missing.');
        } catch (Throwable) {
            $this->failCheck('database.migrations', 'Migrations table check failed.');
        }
    }

    private function checkAppConfig(): void
    {
        filled(config('app.url'))
            ? $this->pass('config.app_url', 'App URL is configured.')
            : $this->failCheck('config.app_url', 'App URL is missing.');
    }

    private function checkStorage(): void
    {
        $publicStorage = public_path('storage');

        file_exists($publicStorage) || is_link($publicStorage)
            ? $this->pass('storage.public_link', 'Public storage link exists.')
            : $this->warnCheck('storage.public_link', 'Public storage link was not found; run php artisan storage:link if public assets are needed.');
    }

    private function checkConnections(): void
    {
        filled(config('queue.default'))
            ? $this->pass('queue.connection', 'Queue connection is configured.', ['connection' => config('queue.default')])
            : $this->failCheck('queue.connection', 'Queue connection is missing.');

        try {
            Cache::store()->getStore();
            $this->pass('cache.connection', 'Cache store is resolvable.', ['store' => config('cache.default')]);
        } catch (Throwable) {
            $this->failCheck('cache.connection', 'Cache store is not resolvable.');
        }

        filled(config('mail.default'))
            ? $this->pass('mail.configured', 'Mail transport is configured by name only.', ['mailer' => config('mail.default')])
            : $this->warnCheck('mail.configured', 'Mail transport is not configured.');
    }

    private function checkExternalServiceStatus(?Tenant $tenant): void
    {
        $setting = $tenant === null ? null : ReviewRequestSendingSetting::query()->where('tenant_id', $tenant->id)->first();

        $this->statusOnly('twilio.configured', $setting?->sms_enabled && (filled($setting?->twilio_account_sid_encrypted) || filled(config('services.twilio.sid'))), 'Twilio SMS setting status checked.');
        $this->statusOnly('slack.configured', $setting?->slack_enabled && filled($setting?->slack_webhook_url_encrypted), 'Slack webhook setting status checked.');
        $this->statusOnly('teams.configured', $setting?->teams_enabled && filled($setting?->teams_webhook_url_encrypted), 'Teams webhook setting status checked.');
        $this->statusOnly('dataforseo.configured', filled(config('services.dataforseo.login')) && filled(config('services.dataforseo.password')), 'DataForSEO credential status checked.');
        $this->statusOnly('business_profile_sync.configured', (bool) config('services.greplio.daily_business_profile_sync_enabled', true), 'Business profile sync setting status checked.');
    }

    private function checkCommands(): void
    {
        $commands = array_keys(Artisan::all());

        foreach ([
            'greplio:send-weekly-reports',
            'greplio:send-overdue-task-reminders',
            'greplio:send-scheduled-review-request-campaigns',
            'greplio:monitor-daily',
            'greplio:check-dataforseo-review-tasks',
            'greplio:check-dataforseo-business-profile-tasks',
        ] as $command) {
            in_array($command, $commands, true)
                ? $this->pass('command.'.$command, $command.' is registered.')
                : $this->failCheck('command.'.$command, $command.' is missing.');
        }
    }

    private function checkRoutes(?Tenant $tenant): void
    {
        if ($tenant === null) {
            $this->warnCheck('routes.tenant_scoped', 'Tenant-scoped route checks skipped because no tenant was selected.');

            return;
        }

        foreach ([
            'overview' => fn (): string => Overview::getUrl([], true, 'dashboard', tenant: $tenant),
            'locations' => fn (): string => LocationResource::getUrl('index', [], true, 'dashboard', tenant: $tenant),
            'reviews' => fn (): string => ReviewResource::getUrl('index', [], true, 'dashboard', tenant: $tenant),
            'review_requests' => fn (): string => ReviewRequestCampaignResource::getUrl('index', [], true, 'dashboard', tenant: $tenant),
            'qr_assets' => fn (): string => ReviewRequestAssetResource::getUrl('index', [], true, 'dashboard', tenant: $tenant),
            'tasks' => fn (): string => ReputationTaskResource::getUrl('index', [], true, 'dashboard', tenant: $tenant),
            'notifications' => fn (): string => AlertNotificationDeliveryResource::getUrl('index', [], true, 'dashboard', tenant: $tenant),
            'weekly_reports' => fn (): string => WeeklyReportResource::getUrl('index', [], true, 'dashboard', tenant: $tenant),
        ] as $key => $resolver) {
            try {
                filled($resolver())
                    ? $this->pass('route.'.$key, $key.' route resolves.')
                    : $this->failCheck('route.'.$key, $key.' route did not resolve.');
            } catch (Throwable) {
                $this->failCheck('route.'.$key, $key.' route resolution failed.');
            }
        }
    }

    private function checkTenantData(?Tenant $tenant): void
    {
        try {
            $this->pass('tenant.count', 'Tenant count checked.', ['count' => Tenant::query()->count()]);
        } catch (Throwable) {
            $this->failCheck('tenant.count', 'Tenant count check failed.');

            return;
        }

        if ($tenant === null) {
            return;
        }

        foreach ([
            'locations' => Location::class,
            'reviews' => Review::class,
            'review_requests' => ReviewRequestCampaign::class,
            'qr_assets' => ReviewRequestAsset::class,
            'tasks' => ReputationTask::class,
            'notification_deliveries' => AlertNotificationDelivery::class,
            'weekly_report_deliveries' => WeeklyReportDelivery::class,
        ] as $key => $model) {
            try {
                $this->pass('tenant_data.'.$key, $key.' count checked.', [
                    'count' => $model::query()->where('tenant_id', $tenant->id)->count(),
                ]);
            } catch (Throwable) {
                $this->failCheck('tenant_data.'.$key, $key.' count check failed.');
            }
        }
    }

    private function checkDocs(): void
    {
        foreach ([
            'docs/greplio-staging-deploy-readiness.md',
            'docs/greplio-operations-readiness.md',
            'docs/greplio-mvp-readiness.md',
        ] as $path) {
            file_exists(base_path($path))
                ? $this->pass('docs.'.$path, $path.' exists.')
                : $this->warnCheck('docs.'.$path, $path.' is missing.');
        }
    }

    private function checkOptionalWriteProbe(): void
    {
        if (! (bool) $this->option('include-write-checks')) {
            $this->warnCheck('write_probe', 'Optional write checks skipped.');

            return;
        }

        $this->warnCheck('write_probe', 'No harmless Greplio write probe is enabled; command remains read-only.');
    }

    private function statusOnly(string $check, bool $configured, string $message): void
    {
        $configured
            ? $this->pass($check, $message, ['configured' => true])
            : $this->warnCheck($check, $message, ['configured' => false]);
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function pass(string $check, string $message, array $context = []): void
    {
        $this->results[] = compact('check', 'message', 'context') + ['status' => 'pass'];
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function warnCheck(string $check, string $message, array $context = []): void
    {
        $this->results[] = compact('check', 'message', 'context') + ['status' => 'warn'];
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function failCheck(string $check, string $message, array $context = []): void
    {
        $this->results[] = compact('check', 'message', 'context') + ['status' => 'fail'];
    }

    private function renderResults(): int
    {
        $summary = [
            'pass' => collect($this->results)->where('status', 'pass')->count(),
            'warn' => collect($this->results)->where('status', 'warn')->count(),
            'fail' => collect($this->results)->where('status', 'fail')->count(),
        ];

        if ((bool) $this->option('json')) {
            $this->line(json_encode([
                'status' => $summary['fail'] > 0 ? 'fail' : ($summary['warn'] > 0 ? 'warn' : 'pass'),
                'summary' => $summary,
                'checks' => $this->results,
            ], JSON_PRETTY_PRINT));
        } else {
            $this->table(['Status', 'Check', 'Message'], collect($this->results)->map(fn (array $result): array => [
                strtoupper($result['status']),
                $result['check'],
                $result['message'],
            ])->all());
        }

        return $summary['fail'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
