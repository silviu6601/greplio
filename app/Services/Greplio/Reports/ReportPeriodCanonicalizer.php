<?php

namespace App\Services\Greplio\Reports;

use App\Constants\ReportPeriodType;
use App\Models\WeeklyReport;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Step 33A — canonical report period rules and origin classification.
 *
 * Production today stores several overlapping families in one table:
 * scheduled `weekly` (Mon–Sun), the customer-success `customer_weekly`
 * (rolling 7 days), legacy `week`/`month` windows, calendar
 * `monthly_value_review`, and ad-hoc manual reports. The canonicalizer gives
 * one vocabulary so history can be read (and later labelled) truthfully.
 */
class ReportPeriodCanonicalizer
{
    public const ORIGIN_SCHEDULED_AUTOMATIC = 'scheduled_automatic';

    public const ORIGIN_MANUAL = 'manual';

    public const ORIGIN_CUSTOMER_SUCCESS_LOOP = 'customer_success_loop';

    public const ORIGIN_MONTHLY_VALUE_REVIEW = 'monthly_value_review';

    public const ORIGIN_EXECUTIVE_REVIEW = 'executive_review';

    public const ORIGIN_LEGACY = 'legacy';

    public const ORIGIN_UNKNOWN = 'unknown';

    /**
     * Canonical weekly window: Monday 00:00 → Sunday 23:59:59 (tenant local).
     *
     * @return array{start: CarbonImmutable, end: CarbonImmutable}
     */
    public function canonicalWeek(CarbonInterface $reference): array
    {
        $start = CarbonImmutable::instance($reference)->startOfWeek(CarbonInterface::MONDAY)->startOfDay();

        return ['start' => $start, 'end' => $start->endOfWeek(CarbonInterface::SUNDAY)->endOfDay()];
    }

    /**
     * Canonical monthly window: first → last day of the calendar month.
     *
     * @return array{start: CarbonImmutable, end: CarbonImmutable}
     */
    public function canonicalMonth(CarbonInterface $reference): array
    {
        $start = CarbonImmutable::instance($reference)->startOfMonth()->startOfDay();

        return ['start' => $start, 'end' => $start->endOfMonth()->endOfDay()];
    }

    /**
     * Whether a stored report matches the canonical period for its type.
     */
    public function isCanonicalPeriod(WeeklyReport $report): bool
    {
        $start = CarbonImmutable::instance($report->period_start)->startOfDay();
        $end = CarbonImmutable::instance($report->period_end)->endOfDay();

        return match ((string) $report->period_type) {
            ReportPeriodType::WEEKLY => $this->sameDay($start, $this->canonicalWeek($start)['start'])
                && $this->sameDay($end, $this->canonicalWeek($start)['end']),
            ReportPeriodType::MONTHLY, ReportPeriodType::MONTHLY_VALUE_REVIEW => $this->sameDay($start, $this->canonicalMonth($start)['start'])
                && $this->sameDay($end, $this->canonicalMonth($start)['end']),
            ReportPeriodType::EXECUTIVE_REVIEW => $this->isCanonicalExecutivePeriod($start, $end),
            default => false,
        };
    }

    /**
     * How this stored report was produced, from its persisted type and window.
     */
    public function origin(WeeklyReport $report): string
    {
        return match ((string) $report->period_type) {
            ReportPeriodType::WEEKLY => self::ORIGIN_SCHEDULED_AUTOMATIC,
            ReportPeriodType::CUSTOMER_WEEKLY, ReportPeriodType::FIRST_MONTH => self::ORIGIN_CUSTOMER_SUCCESS_LOOP,
            ReportPeriodType::MONTHLY_VALUE_REVIEW => self::ORIGIN_MONTHLY_VALUE_REVIEW,
            ReportPeriodType::EXECUTIVE_REVIEW => self::ORIGIN_EXECUTIVE_REVIEW,
            ReportPeriodType::MONTHLY => self::ORIGIN_MANUAL,
            ReportPeriodType::DAILY, ReportPeriodType::CUSTOM => self::ORIGIN_MANUAL,
            default => in_array((string) $report->period_type, (array) config('services.greplio.reports.legacy_period_types', []), true)
                ? self::ORIGIN_LEGACY
                : self::ORIGIN_UNKNOWN,
        };
    }

    /**
     * Canonical family for history grouping (weekly, monthly, daily, custom).
     */
    public function family(WeeklyReport $report): string
    {
        return match ((string) $report->period_type) {
            ReportPeriodType::WEEKLY, ReportPeriodType::CUSTOMER_WEEKLY, 'week' => 'weekly',
            ReportPeriodType::MONTHLY, ReportPeriodType::MONTHLY_VALUE_REVIEW, ReportPeriodType::FIRST_MONTH, 'month' => 'monthly',
            ReportPeriodType::EXECUTIVE_REVIEW => 'executive',
            ReportPeriodType::DAILY => 'daily',
            default => 'custom',
        };
    }

    /**
     * True when this report's window overlaps another report in the same family
     * and scope — the pattern that made the current history look duplicated.
     */
    public function overlaps(WeeklyReport $a, WeeklyReport $b): bool
    {
        if ($this->family($a) !== $this->family($b)) {
            return false;
        }

        if ((string) $a->location_scope_key !== (string) $b->location_scope_key) {
            return false;
        }

        return CarbonImmutable::instance($a->period_start)->lte(CarbonImmutable::instance($b->period_end))
            && CarbonImmutable::instance($b->period_start)->lte(CarbonImmutable::instance($a->period_end));
    }

    private function sameDay(CarbonInterface $a, CarbonInterface $b): bool
    {
        return $a->toDateString() === $b->toDateString();
    }

    /**
     * Step 43 — a canonical executive review covers either a whole calendar
     * month (the 30-day primary review) or a whole Monday–Sunday week (7-day).
     */
    private function isCanonicalExecutivePeriod(CarbonImmutable $start, CarbonImmutable $end): bool
    {
        $month = $this->canonicalMonth($start);
        if ($this->sameDay($start, $month['start']) && $this->sameDay($end, $month['end'])) {
            return true;
        }

        $week = $this->canonicalWeek($start);

        return $this->sameDay($start, $week['start']) && $this->sameDay($end, $week['end']);
    }
}
