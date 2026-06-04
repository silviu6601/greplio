<?php

namespace App\Services\Greplio;

use App\Constants\ReportPeriodType;
use App\Models\Tenant;
use App\Models\WeeklyReport;
use DateTimeInterface;

class WeeklyReportService
{
    public function __construct(
        private ReputationReportService $reputationReportService,
    ) {}

    public function generateForTenant(Tenant $tenant, DateTimeInterface|string $periodStart, DateTimeInterface|string $periodEnd): WeeklyReport
    {
        return $this->reputationReportService->generateReport(
            $tenant,
            ReportPeriodType::WEEKLY,
            $periodStart,
            $periodEnd,
        );
    }
}
