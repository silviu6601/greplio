<?php

namespace App\Services\Greplio\Agency;

use App\Constants\AgencyAuditEventType;
use App\Constants\GreplioCapability;
use App\Constants\ReportProfile;
use App\Models\AgencyAccount;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WeeklyReport;
use App\Services\Greplio\Billing\GreplioEntitlementService;
use App\Services\Greplio\GreplioWeeklyExecutiveReportBuilder;

/**
 * Step 16A — client-ready branded report previews (weekly + monthly).
 *
 * Reuses the canonical weekly executive report builder; monthly is a natural
 * period selection over the same canonical data. No live sends in V1 —
 * previews only. No causal language, no fabricated ROI.
 */
class GreplioAgencyReportService
{
    public const PERIOD_TYPES = ['week', 'month'];

    public function __construct(
        private GreplioWeeklyExecutiveReportBuilder $builder,
        private AgencyAccessService $access,
        private AgencyRelationshipService $relationships,
    ) {}

    /**
     * Generate (or refresh) a client report preview. Does not send anything.
     *
     * @return array<string, mixed>
     */
    public function generatePreview(
        AgencyAccount $agency,
        Tenant $tenant,
        User $user,
        string $periodType = 'week',
    ): array {
        if (! in_array($periodType, self::PERIOD_TYPES, true)) {
            $periodType = 'week';
        }

        $relationship = $this->access->relationshipFor($agency, $tenant);
        if ($periodType === 'month'
            && ! app(GreplioEntitlementService::class)
                ->canUse($tenant, GreplioCapability::MONTHLY_REPORTS)) {
            return [
                'entitled' => false,
                'reason' => 'plan_not_entitled',
                'period_type' => $periodType,
                'client' => [
                    'tenant_id' => (int) $tenant->id,
                    'tenant_uuid' => $tenant->uuid,
                    'name' => (string) ($relationship?->display_name_override ?? $tenant->name),
                ],
                'delivery' => 'preview_only',
                'causality' => 'not_claimed',
                'no_fake_roi' => true,
            ];
        }
        $owner = $this->tenantOwnerUser($tenant) ?? $user;
        $result = $this->builder->build($tenant, $owner, $periodType);
        /** @var WeeklyReport $report */
        $report = $result['report'];

        $profile = (string) ($relationship?->metadata['report_profile'] ?? ReportProfile::EXECUTIVE);
        $branding = $this->brandingFor($agency, $tenant);

        $this->relationships->recordAudit($agency, $user, AgencyAuditEventType::REPORT_GENERATED, 'report', (int) $report->id, [
            'tenant_id' => $tenant->id,
            'period_type' => $periodType,
            'report_id' => $report->id,
            'delivery' => 'preview_only',
        ]);

        return [
            'report' => [
                'id' => (int) $report->id,
                'period_type' => $report->period_type,
                'period_start' => $report->period_start?->toDateString(),
                'period_end' => $report->period_end?->toDateString(),
                'generated_at' => $report->generated_at?->toDateTimeString(),
                'summary_text' => $report->summary_text,
                'metrics' => $report->metrics,
                'recommended_actions' => $report->recommended_actions,
            ],
            'client' => [
                'tenant_id' => (int) $tenant->id,
                'tenant_uuid' => $tenant->uuid,
                'name' => (string) ($relationship?->display_name_override ?? $tenant->name),
            ],
            'branding' => $branding,
            'profile' => $profile,
            'approval_mode' => (string) ($relationship?->metadata['approval_mode'] ?? 'auto_generate'),
            'delivery' => 'preview_only',
            'causality' => 'not_claimed',
            'no_fake_roi' => true,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function brandingFor(AgencyAccount $agency, Tenant $tenant): array
    {
        $relationship = $this->access->relationshipFor($agency, $tenant);
        $whiteLabel = app(GreplioEntitlementService::class)
            ->agencyEntitlements($agency)['white_label_entitled'];

        return [
            'agency_name' => (string) $agency->name,
            'client_display_name' => (string) ($relationship?->display_name_override ?? $tenant->name),
            'logo_path' => $whiteLabel ? $agency->logo_path : null,
            'report_header' => $whiteLabel ? $agency->report_header : null,
            'report_footer' => $whiteLabel ? $agency->report_footer : null,
            'contact_email' => $whiteLabel ? $agency->contact_email : null,
            'accent_color' => $whiteLabel ? $agency->accent_color : null,
            'default_greplio_branding' => $whiteLabel ? ($agency->logo_path === null) : true,
        ];
    }

    private function tenantOwnerUser(Tenant $tenant): ?User
    {
        return User::query()
            ->whereHas('tenants', fn ($query) => $query->whereKey($tenant->id))
            ->first();
    }
}
