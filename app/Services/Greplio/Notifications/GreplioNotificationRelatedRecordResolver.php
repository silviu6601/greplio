<?php

namespace App\Services\Greplio\Notifications;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\CustomerIssues;
use App\Filament\Dashboard\Resources\BusinessProfileSnapshots\BusinessProfileSnapshotResource;
use App\Filament\Dashboard\Resources\GreplioAlerts\GreplioAlertResource;
use App\Filament\Dashboard\Resources\Locations\LocationResource;
use App\Filament\Dashboard\Resources\MonthlyValueReviews\MonthlyValueReviewResource;
use App\Filament\Dashboard\Resources\ReputationTasks\ReputationTaskResource;
use App\Filament\Dashboard\Resources\ReviewReplyDrafts\ReviewReplyDraftResource;
use App\Filament\Dashboard\Resources\ReviewRequestCampaigns\ReviewRequestCampaignResource;
use App\Filament\Dashboard\Resources\ReviewRiskAlerts\ReviewRiskAlertResource;
use App\Filament\Dashboard\Resources\Reviews\ReviewResource;
use App\Filament\Dashboard\Resources\WeeklyReports\WeeklyReportResource;
use App\Models\AlertNotificationDelivery;
use App\Models\BusinessProfileSnapshot;
use App\Models\GreplioAlert;
use App\Models\Location;
use App\Models\ReputationTask;
use App\Models\Review;
use App\Models\ReviewReplyDraft;
use App\Models\ReviewRequestCampaign;
use App\Models\ReviewRiskAlert;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WeeklyReport;
use App\Services\Greplio\Access\LocationAccessService;
use App\Services\Greplio\CustomerSuccess\GreplioMonthlyValueReviewService;
use App\Services\Greplio\HqReportLocationScopeService;
use App\Services\TenantPermissionService;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Model;

class GreplioNotificationRelatedRecordResolver
{
    public function __construct(
        private LocationAccessService $locationAccessService,
        private HqReportLocationScopeService $reportLocationScopeService,
        private TenantPermissionService $tenantPermissionService,
    ) {}

    /**
     * @return array{type: string, id: int, record: Model, label: string, status: string|null, location_id: int|null}|null
     */
    public function resolve(AlertNotificationDelivery|GreplioAlert $notificationOrDelivery): ?array
    {
        $alert = $notificationOrDelivery instanceof AlertNotificationDelivery
            ? $notificationOrDelivery->alert
            : $notificationOrDelivery;

        if (! $alert instanceof GreplioAlert) {
            return null;
        }

        $alert->loadMissing('review', 'reviewReplyDraft', 'reviewRiskAlert', 'reputationTask', 'location', 'businessProfileSnapshot');

        $metadataRecord = $this->metadataRecord($alert);

        if ($metadataRecord === null && $this->hasExplicitMetadataReference($alert)) {
            return null;
        }

        return $this->firstResolved([
            [$alert->reputationTask, 'reputation_task'],
            [$alert->review, 'review'],
            [$alert->reviewReplyDraft, 'review_reply_draft'],
            [$alert->reviewRiskAlert, 'risk_alert'],
            [$alert->businessProfileSnapshot, 'business_profile_snapshot'],
            [$metadataRecord, null],
            [$alert->location, 'location'],
            [$alert, 'greplio_alert'],
        ]);
    }

    /**
     * @param  array{type: string, id: int, record: Model, label: string, status: string|null, location_id: int|null}  $resolved
     */
    public function canViewRelatedRecord(User $user, Tenant $tenant, array $resolved): bool
    {
        $record = $resolved['record'];

        if ((int) ($record->tenant_id ?? 0) !== (int) $tenant->id || ! $user->canAccessTenant($tenant)) {
            return false;
        }

        if (! $this->hasPermissionFor($user, $tenant, $record)) {
            return false;
        }

        if ($record instanceof WeeklyReport) {
            return WeeklyReport::query()
                ->whereKey($record->id)
                ->tap(fn ($query) => $this->reportLocationScopeService->scopeQueryForViewer($query, $user, $tenant))
                ->exists();
        }

        $locationId = $resolved['location_id'];

        return $locationId === null || $this->locationAccessService->canAccessLocation($user, $tenant, $locationId);
    }

    /**
     * @param  array{type: string, id: int, record: Model, label: string, status: string|null, location_id: int|null}  $resolved
     */
    public function urlFor(User $user, Tenant $tenant, array $resolved): ?string
    {
        if (! $this->canViewRelatedRecord($user, $tenant, $resolved)) {
            return null;
        }

        $record = $resolved['record'];

        return match (true) {
            $record instanceof ReputationTask => ReputationTaskResource::getUrl('edit', ['record' => $record], true, 'dashboard', tenant: $tenant),
            $record instanceof ReviewRequestCampaign => ReviewRequestCampaignResource::getUrl('edit', ['record' => $record], true, 'dashboard', tenant: $tenant),
            $record instanceof WeeklyReport && $record->period_type === GreplioMonthlyValueReviewService::KIND => MonthlyValueReviewResource::getUrl('view', ['record' => $record], true, 'dashboard', tenant: $tenant),
            $record instanceof WeeklyReport => WeeklyReportResource::getUrl('view', ['record' => $record], true, 'dashboard', tenant: $tenant),
            $record instanceof Location => LocationResource::getUrl('view', ['record' => $record], true, 'dashboard', tenant: $tenant),
            $record instanceof BusinessProfileSnapshot => BusinessProfileSnapshotResource::getUrl('view', ['record' => $record], true, 'dashboard', tenant: $tenant),
            $record instanceof GreplioAlert => GreplioAlertResource::getUrl('view', ['record' => $record], true, 'dashboard', tenant: $tenant),
            $record instanceof Review => ReviewResource::getUrl('view', ['record' => $record], true, 'dashboard', tenant: $tenant),
            /*
             * Step 26B.1 / Step 38A.1 — a notification about a legacy risk alert
             * now opens the Customer Issues business-problem board while it owns
             * the customer experience; the legacy detail route returns only with
             * rollback.
             */
            $record instanceof ReviewRiskAlert => config('services.greplio.customer_issues.enabled', true)
                ? CustomerIssues::getUrl([], true, 'dashboard', tenant: $tenant)
                : ReviewRiskAlertResource::getUrl('view', ['record' => $record], true, 'dashboard', tenant: $tenant),
            $record instanceof ReviewReplyDraft => ReviewReplyDraftResource::getUrl('view', ['record' => $record], true, 'dashboard', tenant: $tenant),
            default => null,
        };
    }

    public function labelFor(AlertNotificationDelivery|GreplioAlert $notificationOrDelivery): string
    {
        $resolved = $this->resolve($notificationOrDelivery);

        if ($resolved === null) {
            return __('Unavailable');
        }

        $tenant = Filament::getTenant();
        $user = auth()->user();

        if (! $tenant instanceof Tenant || ! $user instanceof User || ! $this->canViewRelatedRecord($user, $tenant, $resolved)) {
            return __('Not available');
        }

        return $resolved['label'];
    }

    /**
     * @param  array<int, array{0: mixed, 1: string|null}>  $candidates
     * @return array{type: string, id: int, record: Model, label: string, status: string|null, location_id: int|null}|null
     */
    private function firstResolved(array $candidates): ?array
    {
        foreach ($candidates as [$record, $type]) {
            if ($record instanceof Model) {
                return $this->resolved($record, $type ?? $this->typeFor($record));
            }
        }

        return null;
    }

    private function metadataRecord(GreplioAlert $alert): ?Model
    {
        $metadata = $alert->metadata ?? [];
        $type = $metadata['related_type'] ?? $metadata['record_type'] ?? null;
        $id = $metadata['related_id'] ?? $metadata['record_id'] ?? null;

        if (! is_string($type) || ! is_numeric($id)) {
            return $this->metadataRecordFromKnownKeys($alert);
        }

        return match ($type) {
            'review_request_campaign', 'campaign' => ReviewRequestCampaign::query()->find((int) $id),
            'weekly_report', 'hq_report' => WeeklyReport::query()->find((int) $id),
            'location' => Location::query()->find((int) $id),
            'business_profile_snapshot', 'profile_issue' => BusinessProfileSnapshot::query()->find((int) $id),
            'review' => Review::query()->find((int) $id),
            'risk_alert', 'review_risk_alert' => ReviewRiskAlert::query()->find((int) $id),
            'review_reply_draft' => ReviewReplyDraft::query()->find((int) $id),
            'reputation_task', 'task' => ReputationTask::query()->find((int) $id),
            default => null,
        };
    }

    private function hasExplicitMetadataReference(GreplioAlert $alert): bool
    {
        $metadata = $alert->metadata ?? [];

        return isset($metadata['related_type'], $metadata['related_id'])
            || isset($metadata['record_type'], $metadata['record_id']);
    }

    private function metadataRecordFromKnownKeys(GreplioAlert $alert): ?Model
    {
        $metadata = $alert->metadata ?? [];

        return collect([
            isset($metadata['review_request_campaign_id']) ? ReviewRequestCampaign::query()->find((int) $metadata['review_request_campaign_id']) : null,
            isset($metadata['weekly_report_id']) ? WeeklyReport::query()->find((int) $metadata['weekly_report_id']) : null,
            isset($metadata['location_id']) ? Location::query()->find((int) $metadata['location_id']) : null,
        ])->first(fn ($record): bool => $record instanceof Model);
    }

    /**
     * @return array{type: string, id: int, record: Model, label: string, status: string|null, location_id: int|null}
     */
    private function resolved(Model $record, string $type): array
    {
        return [
            'type' => $type,
            'id' => (int) $record->getKey(),
            'record' => $record,
            'label' => str($type)->headline()->toString().': '.$record->getKey(),
            'status' => is_string($record->status ?? null) ? $record->status : null,
            'location_id' => $this->locationIdFor($record),
        ];
    }

    private function typeFor(Model $record): string
    {
        return match (true) {
            $record instanceof ReputationTask => 'reputation_task',
            $record instanceof Review => 'review',
            $record instanceof ReviewReplyDraft => 'review_reply_draft',
            $record instanceof ReviewRiskAlert => 'risk_alert',
            $record instanceof Location => 'location',
            $record instanceof ReviewRequestCampaign => 'review_request_campaign',
            $record instanceof WeeklyReport => 'weekly_report',
            $record instanceof BusinessProfileSnapshot => 'business_profile_snapshot',
            $record instanceof GreplioAlert => 'greplio_alert',
            default => 'record',
        };
    }

    private function locationIdFor(Model $record): ?int
    {
        if ($record instanceof Location) {
            return (int) $record->id;
        }

        if ($record instanceof WeeklyReport) {
            return null;
        }

        return isset($record->location_id) ? (int) $record->location_id : null;
    }

    private function hasPermissionFor(User $user, Tenant $tenant, Model $record): bool
    {
        $permission = match (true) {
            $record instanceof Location => TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS,
            $record instanceof ReviewRequestCampaign => TenancyPermissionConstants::PERMISSION_VIEW_REVIEW_REQUESTS,
            default => TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
        };

        return $this->tenantPermissionService->tenantUserHasPermissionTo($tenant, $user, $permission);
    }
}
