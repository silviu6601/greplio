<?php

namespace App\Services\Greplio\Reports;

use App\Models\Tenant;
use Carbon\CarbonInterface;

/**
 * Step 33A — the vNext executive report contract (shadow).
 *
 * Deterministic sections are always complete. The optional executive summary
 * comes from stored report intelligence (never an AI call on render).
 */
class ReportExecutiveReportService
{
    public function __construct(
        private readonly ReportTruthPacketBuilder $packets,
        private readonly ReportExecutiveIntelligence $intelligence,
    ) {}

    /**
     * @param  array<int, int>  $locationIds
     * @return array{packet: array<string, mixed>, report: array<string, mixed>}
     */
    public function build(Tenant $tenant, CarbonInterface $start, CarbonInterface $end, array $locationIds, string $periodType = 'weekly'): array
    {
        $packet = $this->packets->build($tenant, $start, $end, $locationIds, $periodType);
        $stored = $this->intelligence->currentSummary($tenant, $packet);

        return ['packet' => $packet, 'report' => $this->compose($packet, $stored)];
    }

    /**
     * @param  array<string, mixed>  $packet
     * @param  array<string, mixed>|null  $executive
     * @return array<string, mixed>
     */
    public function compose(array $packet, ?array $executive): array
    {
        return [
            'contract' => 'greplio-report-executive:v1',
            'period' => $packet['period'],
            'scope' => $packet['scope'],
            /*
             * Step 33B.1 — the per-location rows are part of the contract: the
             * Locations section and the "Locations need attention" metric must
             * read the same canonical dataset.
             */
            'locations' => $packet['locations'] ?? [],
            'A_executive_summary' => $this->executiveSummary($packet, $executive),
            'B_needs_your_attention' => $this->attention($packet, $executive),
            'C_what_changed' => $this->whatChanged($packet),
            'D_what_greplio_did' => $this->whatGreplioDid($packet),
            'E_outcomes' => $this->outcomes($packet, $executive),
            'F_location_priorities' => $this->locationPriorities($packet),
            'G_what_happens_next' => $this->whatHappensNext($packet, $executive),
            'evidence' => [
                'fact_count' => count($packet['facts']),
                'provenance' => $packet['provenance'],
            ],
            'ai_used' => $executive !== null,
        ];
    }

    /**
     * @param  array<string, mixed>  $packet
     * @param  array<string, mixed>|null  $executive
     * @return array<int, string>
     */
    private function executiveSummary(array $packet, ?array $executive): array
    {
        if ($executive !== null && ($executive['executive_summary'] ?? []) !== []) {
            return (array) $executive['executive_summary'];
        }

        /* Deterministic fallback: the report is fully useful without any AI. */
        $lines = [
            __('Greplio monitored :count locations from :start to :end.', [
                'count' => $packet['scope']['location_count'],
                'start' => $packet['period']['start'],
                'end' => $packet['period']['end'],
            ]),
            __(':new new reviews were stored this period (:previous in the previous period).', [
                'new' => $packet['reviews']['new_reviews_period'],
                'previous' => $packet['reviews']['new_reviews_previous_period'],
            ]),
            count($packet['needs_you']) > 0
                ? trans_choice('{1} :count item needs your attention.|[2,*] :count items need your attention.', count($packet['needs_you']), ['count' => count($packet['needs_you'])])
                : __('Nothing needs your attention right now.'),
        ];

        return array_slice($lines, 0, (int) config('services.greplio.reports.executive.max_summary_statements', 3));
    }

    /**
     * @param  array<string, mixed>  $packet
     * @param  array<string, mixed>|null  $executive
     * @return array{items: array<int, array<string, mixed>>, empty_message: string|null, priority: array<int, string>}
     */
    private function attention(array $packet, ?array $executive): array
    {
        return [
            'items' => $packet['needs_you'],
            'empty_message' => $packet['needs_you'] === [] ? __('Nothing needs your attention right now.') : null,
            'priority' => (array) ($executive['attention_priority'] ?? []),
        ];
    }

    /**
     * @param  array<string, mixed>  $packet
     * @return array<int, array<string, mixed>>
     */
    private function whatChanged(array $packet): array
    {
        return array_values(array_filter(
            $packet['facts'],
            fn (array $fact): bool => in_array($fact['kind'], [
                'rating_change', 'review_count_change', 'new_reviews', 'recurring_issue', 'needs_attention',
            ], true),
        ));
    }

    /**
     * @param  array<string, mixed>  $packet
     * @return array<string, array<int, string>>
     */
    private function whatGreplioDid(array $packet): array
    {
        $work = $packet['greplio_work'];

        return [
            'completed' => array_values(array_filter([
                $work['approved_replies_published'] > 0
                    ? trans_choice('{1} approved reply was published to Google.|[2,*] :count approved replies were published to Google.', $work['approved_replies_published'], ['count' => $work['approved_replies_published']])
                    : null,
                $work['review_campaigns_sent'] > 0
                    ? trans_choice('{1} review request campaign was sent.|[2,*] :count review request campaigns were sent.', $work['review_campaigns_sent'], ['count' => $work['review_campaigns_sent']])
                    : null,
                $work['profile_issues_diagnosed'] > 0
                    ? trans_choice('{1} Google profile issue was diagnosed.|[2,*] :count Google profile issues were diagnosed.', $work['profile_issues_diagnosed'], ['count' => $work['profile_issues_diagnosed']])
                    : null,
                trans_choice('{1} location was monitored through the period.|[2,*] :count locations were monitored through the period.', $work['locations_monitored'], ['count' => $work['locations_monitored']]),
            ])),
            'prepared_waiting_for_approval' => array_values(array_filter([
                $work['reply_drafts_generated'] > 0
                    ? trans_choice('{1} review reply draft was prepared for your review.|[2,*] :count review reply drafts were prepared for your review.', $work['reply_drafts_generated'], ['count' => $work['reply_drafts_generated']])
                    : null,
                $work['review_campaigns_prepared'] > 0
                    ? trans_choice('{1} review request campaign was prepared.|[2,*] :count review request campaigns were prepared.', $work['review_campaigns_prepared'], ['count' => $work['review_campaigns_prepared']])
                    : null,
            ])),
            'automatic_monitoring_or_maintenance' => [
                __('Greplio continued monitoring reviews, profile data and customer issues for this scope.'),
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $packet
     * @param  array<string, mixed>|null  $executive
     * @return array<string, mixed>
     */
    private function outcomes(array $packet, ?array $executive): array
    {
        $observed = $packet['outcomes']['observed'];
        $lines = [];

        if (($observed['new_reviews_changed'] ?? null) !== null) {
            $lines[] = (string) $observed['new_reviews_changed'];
        }

        foreach ($packet['profile']['rating_changed_locations'] as $change) {
            $lines[] = __('The verified Google rating at :location moved :from → :to.', [
                'location' => $change['location_name'],
                'from' => $change['from'],
                'to' => $change['to'],
            ]);
        }

        foreach ($packet['profile']['review_count_changed_locations'] as $change) {
            $lines[] = __('The verified Google review count at :location moved :from → :to (:delta).', [
                'location' => $change['location_name'],
                'from' => $change['from'],
                'to' => $change['to'],
                'delta' => ($change['delta'] >= 0 ? '+' : '').$change['delta'],
            ]);
        }

        /*
         * Step 38A.2 — customer problems are current canonical state, not a
         * reconstructed period movement (no group-level transition history is
         * persisted), so they are reported as what is true now.
         */
        $problems = (array) ($packet['customer_problems'] ?? []);
        $needsAttention = (int) ($problems['needs_attention'] ?? 0);
        $watching = (int) ($problems['watching'] ?? 0);

        if ($needsAttention > 0 || $watching > 0) {
            $lines[] = trans_choice(
                '{1} :count customer problem needs attention|[2,*] :count customer problems need attention',
                $needsAttention,
                ['count' => $needsAttention],
            ).($watching > 0
                ? ' '.__('and :count :noun being watched.', [
                    'count' => $watching,
                    'noun' => $watching === 1 ? __('problem is') : __('problems are'),
                ])
                : '.');
        }

        if (($observed['profile_issues_resolved'] ?? 0) > 0) {
            $lines[] = trans_choice('{1} Google profile issue was resolved in this period.|[2,*] :count Google profile issues were resolved in this period.', $observed['profile_issues_resolved'], ['count' => $observed['profile_issues_resolved']]);
        }

        return [
            'observed_change' => $lines,
            'verified_outcome' => (array) ($packet['outcomes']['verified_outcome'] ?? []),
            'too_early_to_judge' => (array) ($packet['outcomes']['too_early_to_judge'] ?? []),
            'summary' => (array) ($executive['outcome_summary'] ?? []),
            'causation_claimed' => false,
            'statement' => $packet['outcomes']['statement'],
        ];
    }

    /**
     * @param  array<string, mixed>  $packet
     * @return array<int, array<string, mixed>>
     */
    private function locationPriorities(array $packet): array
    {
        if ($packet['scope']['location_count'] < 2) {
            return [];
        }

        return collect($packet['locations'])
            ->reject(fn (array $location): bool => $location['status'] === 'HEALTHY')
            ->map(fn (array $location): array => [
                'location_id' => $location['location_id'],
                'location_name' => $location['location_name'],
                'status' => $location['status'],
                'why_it_matters' => $location['open_issues'] > 0
                    ? trans_choice('{1} open customer issue is being tracked.|[2,*] :count open customer issues are being tracked.', $location['open_issues'], ['count' => $location['open_issues']])
                    : __('New review activity is lower than the previous period.'),
                'next_step' => $location['open_issues'] > 0
                    ? __('Review the tracked issue and its prepared action.')
                    : __('Watch the next period before deciding.'),
                'who_is_handling_it' => $location['open_issues'] > 0 ? 'customer' : 'greplio',
            ])
            ->values()
            ->all();
    }

    /**
     * @param  array<string, mixed>  $packet
     * @param  array<string, mixed>|null  $executive
     * @return array<int, mixed>
     */
    private function whatHappensNext(array $packet, ?array $executive): array
    {
        if ($executive !== null && ($executive['next_period_focus'] ?? []) !== []) {
            return (array) $executive['next_period_focus'];
        }

        return array_map(fn (array $step): string => (string) $step['description'], $packet['next_steps']);
    }
}
