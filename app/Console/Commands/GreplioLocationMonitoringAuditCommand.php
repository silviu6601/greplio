<?php

namespace App\Console\Commands;

use App\Constants\LocationStatus;
use App\Constants\ReviewReplyDraftStatus;
use App\Constants\ReviewRiskAlertStatus;
use App\Models\BusinessProfileSyncRun;
use App\Models\ExternalLocationIdentity;
use App\Models\Location;
use App\Models\LocationSeoProviderTask;
use App\Models\LocationSeoSuggestion;
use App\Models\ReputationTask;
use App\Models\ReviewReplyDraft;
use App\Models\ReviewRiskAlert;
use App\Models\ReviewSyncRun;
use App\Models\Tenant;
use App\Models\WeeklyReport;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

#[Signature('greplio:location-monitoring-audit {--tenant= : Tenant id} {--location= : Location id} {--json : Emit machine-readable JSON}')]
#[Description('Audit Greplio location monitoring readiness without exposing provider secrets or IDs.')]
class GreplioLocationMonitoringAuditCommand extends Command
{
    public function handle(): int
    {
        $payload = [
            'provider_credentials_configured' => $this->providerReady(),
            'locations' => $this->locations()->get()->map(fn (Location $location): array => $this->locationPayload($location))->all(),
        ];

        if ($this->option('json')) {
            $this->line(json_encode($payload, JSON_PRETTY_PRINT));

            return self::SUCCESS;
        }

        $this->components->twoColumnDetail('provider_credentials_configured', $payload['provider_credentials_configured'] ? 'yes' : 'no');

        foreach ($payload['locations'] as $location) {
            $this->newLine();
            $this->line('Location: '.$location['location']);
            $this->table(['check', 'status'], [
                ['tenant', $location['tenant']],
                ['active_monitored', $location['active_monitored'] ? 'yes' : 'no'],
                ['external_identity_present', $location['external_identity_present'] ? 'yes' : 'no'],
                ['latest_review_sync_status', $location['latest_review_sync_status']],
                ['latest_business_profile_sync_status', $location['latest_business_profile_sync_status']],
                ['latest_seo_provider_task_status', $location['latest_seo_provider_task_status']],
                ['seo_suggestion_count', (string) $location['seo_suggestion_count']],
                ['open_risk_alerts_count', (string) $location['open_risk_alerts_count']],
                ['pending_reply_drafts_count', (string) $location['pending_reply_drafts_count']],
                ['open_staff_tasks_count', (string) $location['open_staff_tasks_count']],
                ['latest_report_status', $location['latest_report_status']],
                ['report_count', (string) $location['report_count']],
                ['daily_monitoring_eligible', $location['daily_monitoring_eligible'] ? 'yes' : 'no'],
                ['next_expected_action', $location['next_expected_action']],
            ]);
        }

        return self::SUCCESS;
    }

    private function locations(): Builder
    {
        return Location::query()
            ->with('tenant')
            ->when(filled($this->option('tenant')), fn (Builder $query): Builder => $query->where('tenant_id', (int) $this->option('tenant')))
            ->when(filled($this->option('location')), fn (Builder $query): Builder => $query->whereKey((int) $this->option('location')))
            ->orderBy('tenant_id')
            ->orderBy('id');
    }

    /**
     * @return array<string, bool|int|string>
     */
    private function locationPayload(Location $location): array
    {
        $externalIdentityPresent = $this->externalIdentityPresent($location);
        $activeMonitored = $location->status === LocationStatus::ACTIVE;

        return [
            'tenant' => $this->safeName($location->tenant?->name, $location->tenant_id),
            'location' => $this->safeName($location->name, $location->id),
            'active_monitored' => $activeMonitored,
            'external_identity_present' => $externalIdentityPresent,
            'latest_review_sync_status' => $this->latestReviewSyncStatus($location),
            'latest_business_profile_sync_status' => $this->latestBusinessProfileSyncStatus($location),
            'latest_seo_provider_task_status' => $this->latestSeoProviderTaskStatus($location),
            'seo_suggestion_count' => LocationSeoSuggestion::query()->where('tenant_id', $location->tenant_id)->where('location_id', $location->id)->count(),
            'open_risk_alerts_count' => ReviewRiskAlert::query()->where('tenant_id', $location->tenant_id)->where('location_id', $location->id)->where('status', ReviewRiskAlertStatus::OPEN)->count(),
            'pending_reply_drafts_count' => ReviewReplyDraft::query()->where('tenant_id', $location->tenant_id)->where('location_id', $location->id)->whereIn('status', [ReviewReplyDraftStatus::DRAFT, ReviewReplyDraftStatus::PENDING_REVIEW, ReviewReplyDraftStatus::NEEDS_APPROVAL])->count(),
            'open_staff_tasks_count' => ReputationTask::query()->where('tenant_id', $location->tenant_id)->where('location_id', $location->id)->whereIn('status', ['open', 'in_progress', 'overdue'])->count(),
            'latest_report_status' => $this->latestReportStatus($location->tenant),
            'report_count' => $this->reportCount($location->tenant),
            'daily_monitoring_eligible' => $activeMonitored && $externalIdentityPresent,
            'provider_credentials_configured' => $this->providerReady(),
            'next_expected_action' => $this->nextExpectedAction($activeMonitored, $externalIdentityPresent),
        ];
    }

    private function externalIdentityPresent(Location $location): bool
    {
        return ExternalLocationIdentity::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->where('provider_slug', 'google')
            ->where(function (Builder $query): void {
                $query->whereNotNull('cid')
                    ->orWhereNotNull('place_id');
            })
            ->exists();
    }

    private function latestReviewSyncStatus(Location $location): string
    {
        return (string) (ReviewSyncRun::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->latest('updated_at')
            ->value('status') ?? 'none');
    }

    private function latestBusinessProfileSyncStatus(Location $location): string
    {
        return (string) (BusinessProfileSyncRun::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->latest('updated_at')
            ->value('status') ?? 'none');
    }

    private function latestSeoProviderTaskStatus(Location $location): string
    {
        return (string) (LocationSeoProviderTask::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->latest('updated_at')
            ->value('status') ?? 'none');
    }

    private function latestReportStatus(?Tenant $tenant): string
    {
        if ($tenant === null) {
            return 'none';
        }

        $report = WeeklyReport::query()
            ->where('tenant_id', $tenant->id)
            ->latest('generated_at')
            ->latest('updated_at')
            ->first();

        if ($report === null) {
            return 'none';
        }

        return $report->generated_at === null ? 'draft' : 'generated';
    }

    private function reportCount(?Tenant $tenant): int
    {
        if ($tenant === null) {
            return 0;
        }

        return WeeklyReport::query()
            ->where('tenant_id', $tenant->id)
            ->count();
    }

    private function nextExpectedAction(bool $activeMonitored, bool $externalIdentityPresent): string
    {
        if (! $activeMonitored) {
            return 'Activate the location when you are ready for Greplio to monitor it.';
        }

        if (! $externalIdentityPresent) {
            return 'Connect a Google Business Profile.';
        }

        if (! $this->providerReady()) {
            return 'Monitoring will start once provider settings are ready.';
        }

        return 'Greplio should monitor this location daily.';
    }

    private function safeName(?string $name, int $id): string
    {
        return blank($name) ? '#'.$id : $name.' (#'.$id.')';
    }

    private function providerReady(): bool
    {
        return filled(config('services.dataforseo.login')) && filled(config('services.dataforseo.password'));
    }
}
