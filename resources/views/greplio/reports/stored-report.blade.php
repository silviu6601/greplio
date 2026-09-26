{{--
    Step 43 — dispatch a stored report to its customer-facing layout.

    Both layouts are rendered from persisted data only; neither recomputes a
    business metric nor calls AI/provider on render.
--}}
@php($storedRecord = $this->getRecord())

@if ($storedRecord instanceof \App\Models\WeeklyReport && (string) $storedRecord->period_type === \App\Constants\ReportPeriodType::EXECUTIVE_REVIEW)
    @include('greplio.reports.executive-business-review')
@else
    @include('greplio.reports.executive-report')
@endif
