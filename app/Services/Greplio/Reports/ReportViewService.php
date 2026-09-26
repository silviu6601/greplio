<?php

namespace App\Services\Greplio\Reports;

use App\Constants\ReportPeriodType;
use App\Models\ReportSchedule;
use App\Models\Tenant;
use App\Models\WeeklyReport;
use App\Models\WeeklyReportDelivery;
use Carbon\CarbonImmutable;

/**
 * Step 33B — the Reports presentation view-model.
 *
 * It never recomputes business truth: every number comes from the Step 33A
 * truth packet (or the stored executive summary). No AI call happens here, so
 * rendering Reports and opening a report stay free of model/provider calls.
 */
class ReportViewService
{
    public function __construct(
        private readonly ReportPeriodCanonicalizer $canonicalizer,
        private readonly ReportExecutiveReportService $reports,
    ) {}

    /**
     * The latest canonical period for a type, in the tenant timezone.
     *
     * @return array{start: CarbonImmutable, end: CarbonImmutable, label: string}
     */
    public function latestCanonicalPeriod(string $periodType): array
    {
        $now = CarbonImmutable::now((string) config('app.timezone'));

        if ($periodType === 'monthly') {
            $window = $this->canonicalizer->canonicalMonth($now->subMonthNoOverflow());
            $label = __('Last month');
        } else {
            $window = $this->canonicalizer->canonicalWeek($now->subWeek());
            $label = __('Last week');
        }

        return ['start' => $window['start'], 'end' => $window['end'], 'label' => $label];
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return array<string, mixed>
     */
    public function forPeriod(Tenant $tenant, string $periodType, array $locationIds = []): array
    {
        $period = $this->latestCanonicalPeriod($periodType);

        $built = $this->reports->build($tenant, $period['start'], $period['end'], $locationIds, $periodType);

        return $built['report'] + [
            'packet' => $built['packet'],
            'period_label' => $period['label'],
            'metrics' => $this->metrics($built['report'], $built['packet']),
            'attention_groups' => $this->attentionGroups($built['report']),
        ];
    }

    /**
     * The vNext contract for a stored report row (any period family/scope).
     *
     * @return array<string, mixed>
     */
    public function forStoredReport(WeeklyReport $report): array
    {
        /*
         * Step 43 — the stored Executive Business Review is the report: it is
         * rendered from its own immutable facts snapshot and is never
         * recomputed on open.
         */
        if ((string) $report->period_type === ReportPeriodType::EXECUTIVE_REVIEW) {
            return app(GreplioExecutiveBusinessReviewService::class)->viewModelFor($report);
        }

        $locationIds = $this->locationIdsFor($report);
        $periodType = $this->canonicalizer->family($report) === 'monthly' ? 'monthly' : 'weekly';

        $built = $this->reports->build(
            $report->tenant,
            CarbonImmutable::instance($report->period_start),
            CarbonImmutable::instance($report->period_end),
            $locationIds,
            $periodType,
        );

        return $built['report'] + [
            'packet' => $built['packet'],
            'metrics' => $this->metrics($built['report'], $built['packet']),
            'attention_groups' => $this->attentionGroups($built['report']),
            'meta' => [
                'report_id' => (int) $report->id,
                'type_label' => $this->typeLabel($report),
                'origin' => $this->canonicalizer->origin($report),
                'origin_label' => $this->originLabel($report),
                'canonical' => $this->canonicalizer->isCanonicalPeriod($report),
                'scope_label' => $this->scopeLabel($report),
                'generated_at' => $this->dateTimeString($report->getAttribute('generated_at')),
            ],
        ];
    }

    /**
     * Compact "This period" metrics: at most four, comparisons only when a real
     * previous-period value exists.
     *
     * @param  array<string, mixed>  $report
     * @param  array<string, mixed>  $packet
     * @return array<int, array{label: string, value: string, comparison: string|null, tone: string}>
     */
    public function metrics(array $report, array $packet): array
    {
        $reviews = $packet['reviews'];

        $metrics = [
            [
                'label' => __('New reviews'),
                'value' => (string) $reviews['new_reviews_period'],
                'comparison' => $this->comparison($reviews['new_reviews_previous_period'], $reviews['new_reviews_period'], __('from :previous')),
                'tone' => $reviews['new_reviews_period'] >= $reviews['new_reviews_previous_period'] ? 'positive' : 'neutral',
            ],
            [
                'label' => __('Average new-review rating'),
                'value' => $reviews['average_new_review_rating_period'] !== null
                    ? number_format((float) $reviews['average_new_review_rating_period'], 2)
                    : __('No data'),
                'comparison' => $reviews['average_new_review_rating_period'] !== null && $reviews['average_new_review_rating_previous_period'] !== null
                    ? $this->comparison((float) $reviews['average_new_review_rating_previous_period'], (float) $reviews['average_new_review_rating_period'], __('from :previous'), decimals: 2)
                    : null,
                'tone' => ($reviews['average_new_review_rating_period'] ?? 0) >= ($reviews['average_new_review_rating_previous_period'] ?? 0) ? 'positive' : 'neutral',
            ],
            [
                'label' => __('Locations monitored'),
                'value' => (string) $packet['scope']['location_count'],
                'comparison' => null,
                'tone' => 'neutral',
            ],
            [
                /* Step 33B.1 — same canonical rows as the Locations section. */
                'label' => __('Locations need attention'),
                'value' => (string) count($this->attentionLocationRows($packet)),
                'comparison' => null,
                'tone' => count($this->attentionLocationRows($packet)) > 0 ? 'warning' : 'positive',
            ],
        ];

        return $metrics;
    }

    /**
     * Group persisted attention items by the customer job they represent.
     *
     * @param  array<string, mixed>  $report
     * @return array<int, array<string, mixed>>
     */
    public function attentionGroups(array $report): array
    {
        $items = (array) ($report['B_needs_your_attention']['items'] ?? []);

        $groups = [
            'customer_issue_open' => [
                'title' => __('Customer problems need attention'),
                'cta_label' => __('Review problems'),
                'cta_target' => 'customer_issues',
            ],
            'reply_awaiting_approval' => [
                'title' => __('Suggested replies waiting for approval'),
                'cta_label' => __('Review replies'),
                'cta_target' => 'reviews',
            ],
            'review_campaign_awaiting_review' => [
                'title' => __('Review campaigns waiting for approval'),
                'cta_label' => __('Review campaigns'),
                'cta_target' => 'review_requests',
            ],
        ];

        $result = [];

        foreach ($groups as $kind => $meta) {
            $matching = array_values(array_filter($items, fn (array $item): bool => ($item['kind'] ?? null) === $kind));

            if ($matching === []) {
                continue;
            }

            $locations = collect($matching)
                ->map(fn (array $item): string => (string) ($item['location_name'] ?? ''))
                ->filter()
                ->unique()
                ->values();

            $result[] = [
                'kind' => $kind,
                'title' => $meta['title'],
                'count' => count($matching),
                'locations' => $locations->all(),
                'location_line' => $locations->count() === 1
                    ? $locations->first()
                    : trans_choice('{1} :count location|[2,*] :count locations', $locations->count(), ['count' => $locations->count()]),
                'cta_label' => $meta['cta_label'],
                'cta_target' => $meta['cta_target'],
            ];
        }

        return $result;
    }

    /**
     * @param  array<string, mixed>  $packet
     * @return array<int, string>
     */
    public function attentionLocations(array $packet): array
    {
        return collect((array) ($packet['needs_you'] ?? []))
            ->map(fn (array $item): string => (string) ($item['location_name'] ?? ''))
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Canonical "needs attention" locations: the packet's own per-location rows.
     *
     * @param  array<string, mixed>  $packet
     * @return array<int, array<string, mixed>>
     */
    public function attentionLocationRows(array $packet): array
    {
        $rows = collect((array) ($packet['locations'] ?? []))
            ->filter(fn (array $row): bool => ($row['status'] ?? null) === 'NEEDS_YOU')
            ->values();

        if ($rows->isNotEmpty()) {
            return $rows->all();
        }

        /* Fallback for packets without per-location rows: attention item names. */
        return array_map(
            fn (string $name): array => ['location_name' => $name, 'status' => 'NEEDS_YOU'],
            $this->attentionLocations($packet),
        );
    }

    /**
     * Canonical-first report history rows for the main page.
     *
     * @return array<int, array<string, mixed>>
     */
    public function historyRows(Tenant $tenant, int $limit = 5, bool $canonicalOnly = true): array
    {
        $reports = WeeklyReport::query()
            ->where('tenant_id', $tenant->getKey())
            ->orderByDesc('period_start')
            ->orderByDesc('id')
            ->get();

        $deliveries = WeeklyReportDelivery::query()
            ->where('tenant_id', $tenant->getKey())
            ->get()
            ->groupBy('weekly_report_id');

        return $reports
            ->filter(fn (WeeklyReport $report): bool => ! $canonicalOnly || $this->canonicalizer->isCanonicalPeriod($report))
            ->take($limit)
            ->map(fn (WeeklyReport $report): array => [
                'id' => (int) $report->id,
                'type_label' => $this->typeLabel($report),
                'period' => ($this->dateString($report->getAttribute('period_start')) ?? '').' – '.($this->dateString($report->getAttribute('period_end')) ?? ''),
                'scope' => $this->scopeLabel($report),
                'origin_label' => $this->originLabel($report),
                'delivery_label' => $this->deliveryLabel($deliveries->get((string) $report->id) ?? collect()),
            ])
            ->values()
            ->all();
    }

    /**
     * Compact delivery settings summary for the bottom card.
     *
     * @return array{weekly: string, monthly: string, recipients: string, schedules: int}
     */
    public function deliverySummary(Tenant $tenant): array
    {
        $schedules = ReportSchedule::query()
            ->where('tenant_id', $tenant->getKey())
            ->where('is_enabled', true)
            ->withCount('recipients')
            ->get();

        $recipients = (int) $schedules->sum('recipients_count');

        return [
            'weekly' => __('Every Monday'),
            'monthly' => __('On the 1st of each month'),
            'recipients' => $recipients === 0
                ? __('People with “Receives reports” enabled')
                : trans_choice('{1} :count recipient|[2,*] :count recipients', $recipients, ['count' => $recipients]),
            'schedules' => $schedules->count(),
        ];
    }

    /**
     * Step 33B.2 — customer status vocabulary. "Healthy" is replaced by
     * "No action needed": Reports describes whether the customer must act, not
     * the business's overall health.
     */
    public function locationStatusLabel(string $status): string
    {
        return match ($status) {
            'NEEDS_YOU' => __('Needs attention'),
            'WATCHING' => __('Watching'),
            default => __('No action needed'),
        };
    }

    public function locationStatusColor(string $status): string
    {
        return match ($status) {
            'NEEDS_YOU' => 'warning',
            'WATCHING' => 'info',
            default => 'success',
        };
    }

    public function typeLabel(WeeklyReport $report): string
    {
        if ($this->canonicalizer->family($report) === 'executive') {
            return __('Business review');
        }

        return $this->canonicalizer->family($report) === 'monthly' ? __('Monthly') : __('Weekly');
    }

    public function originLabel(WeeklyReport $report): string
    {
        return match ($this->canonicalizer->origin($report)) {
            ReportPeriodCanonicalizer::ORIGIN_SCHEDULED_AUTOMATIC => __('Automatic'),
            ReportPeriodCanonicalizer::ORIGIN_CUSTOMER_SUCCESS_LOOP => __('Automatic'),
            ReportPeriodCanonicalizer::ORIGIN_MONTHLY_VALUE_REVIEW => __('Automatic'),
            ReportPeriodCanonicalizer::ORIGIN_EXECUTIVE_REVIEW => __('Automatic'),
            ReportPeriodCanonicalizer::ORIGIN_MANUAL => __('Manual'),
            ReportPeriodCanonicalizer::ORIGIN_LEGACY => __('Earlier format'),
            default => __('Report'),
        };
    }

    /**
     * Step 33B.2 — "Created by" must not describe the report format.
     */
    public function createdByLabel(WeeklyReport $report): string
    {
        return match ($this->canonicalizer->origin($report)) {
            ReportPeriodCanonicalizer::ORIGIN_SCHEDULED_AUTOMATIC,
            ReportPeriodCanonicalizer::ORIGIN_CUSTOMER_SUCCESS_LOOP,
            ReportPeriodCanonicalizer::ORIGIN_MONTHLY_VALUE_REVIEW => __('Automatic'),
            ReportPeriodCanonicalizer::ORIGIN_EXECUTIVE_REVIEW => __('Automatic'),
            ReportPeriodCanonicalizer::ORIGIN_MANUAL => __('Manual'),
            default => __('Legacy'),
        };
    }

    public function scopeLabel(WeeklyReport $report): string
    {
        $key = (string) $report->location_scope_key;

        if ($key === '' || $key === 'all') {
            return __('All locations');
        }

        $locationId = (int) preg_replace('/\D+/', '', $key) ?: null;
        $tenant = $report->tenant;
        $name = $locationId === null || ! $tenant instanceof Tenant
            ? null
            : $tenant->locations()->whereKey($locationId)->value('name');

        return $name !== null ? (string) $name : __('One location');
    }

    /**
     * @return array<int, int>
     */
    private function locationIdsFor(WeeklyReport $report): array
    {
        $key = (string) $report->location_scope_key;

        if ($key === '' || $key === 'all') {
            return [];
        }

        if (is_array($report->location_ids) && $report->location_ids !== []) {
            return array_map('intval', $report->location_ids);
        }

        return [(int) preg_replace('/\D+/', '', $key)];
    }

    private function deliveryLabel(mixed $deliveries): string
    {
        $collection = collect($deliveries);

        if ($collection->isEmpty()) {
            return __('Not delivered');
        }

        return $collection->pluck('status')->unique()->implode(' / ');
    }

    private function comparison(float|int $previous, float|int $current, string $template, int $decimals = 0): ?string
    {
        if ($previous === 0 && $current === 0) {
            return null;
        }

        return __(':template', ['template' => str_replace(':previous', number_format((float) $previous, $decimals), $template)]);
    }

    public function formatDate(mixed $value): string
    {
        return $this->dateString($value) ?? '';
    }

    private function dateString(mixed $value): ?string
    {
        return match (true) {
            $value instanceof \DateTimeInterface => $value->format('Y-m-d'),
            is_string($value) && $value !== '' => CarbonImmutable::parse($value)->format('Y-m-d'),
            default => null,
        };
    }

    private function dateTimeString(mixed $value): ?string
    {
        return match (true) {
            $value instanceof \DateTimeInterface => $value->format('Y-m-d H:i:s'),
            is_string($value) && $value !== '' => CarbonImmutable::parse($value)->format('Y-m-d H:i:s'),
            default => null,
        };
    }
}
