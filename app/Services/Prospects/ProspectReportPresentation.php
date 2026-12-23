<?php

namespace App\Services\Prospects;

use App\Models\ProspectReport;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Normalised, customer-facing presentation for the Growth Audit report.
 *
 * Both the HTML and PDF report templates consume this service so that
 * section content, terminology and ordering stay consistent across the two
 * formats without duplicating the underlying intelligence.
 */
class ProspectReportPresentation
{
    private const CAPABILITY_INTRO = 'Today it audits your profile and prepares drafts for you. Once your Google profile is connected, it can also check read-only for unexpected profile changes. Ranking monitoring and publishing changes to Google are not running yet.';

    /**
     * Commercial market for illustrative calculations. The Greplio subscription
     * price stays in USD; only the customer's own revenue scenario follows the
     * business's country.
     *
     * @return array{code: string, currency: string, locale: string}
     */
    public function market(ProspectReport $report): array
    {
        $country = strtoupper((string) (data_get($report->business_snapshot, 'country_code')
            ?? data_get($report->business_data, 'public_profile.country_code')
            ?? ''));
        $romanian = $country === 'RO'
            || data_get($report->search_demand, 'country') === 'Romania'
            || (bool) preg_match('/\brom[aâ]nia\b|\b(strada|str\.|bulevardul|bd\.)\s|[ăâîșțĂÂÎȘȚ]/u', (string) $report->address);

        return $romanian
            ? ['code' => 'RO', 'currency' => 'RON', 'locale' => 'ro-RO']
            : ['code' => 'US', 'currency' => 'USD', 'locale' => 'en-US'];
    }

    /**
     * @return array<string, mixed>
     */
    public function forReport(ProspectReport $report): array
    {
        return app(ReportSnapshot::class)->presentation($report, fn (): array => $this->compose($report));
    }

    /**
     * @return array<string, mixed>
     */
    private function compose(ProspectReport $report): array
    {
        $presentation = $this->buildPresentation($report);

        $presentation['prepared_work'] = $this->withDeterministicPreparedWork($report, (array) $presentation['prepared_work'], (array) $presentation['market']);

        $readiness = app(PreparedWorkReadiness::class);
        $presentation['prepared_states'] = $readiness->artifactStates((array) $presentation['prepared_work']);
        $presentation['opportunities'] = $this->sortedOpportunities($readiness->opportunities(array_values((array) ($report->opportunities ?? [])), (array) $presentation['prepared_work']));
        // An action plan is already composed from eligible actions in code.
        $isActionPlan = data_get($report->management_plan, '0.source') === GrowthActionPlanner::SOURCE;
        $drafts = (array) data_get($presentation, 'reviews_activity.insights.reply_drafts', []);

        $evidence = app(ReportEvidence::class);
        $presentation['post_drafts'] = $evidence->postDrafts($report, (array) $presentation['prepared_work'], (string) data_get($presentation, 'market.code'), (array) data_get($presentation, 'reviews_activity.insights.positive', []));
        $presentation['prepared_inventory'] = $evidence->preparedInventory((array) $presentation['prepared_work'], $drafts, (array) $presentation['owner_questions'], $presentation['post_drafts']);

        if ($isActionPlan) {
            // The plan is checked against what is prepared now, so every draft has its action.
            $business = (array) $report->business_snapshot;
            data_set($business, 'reviews_activity.reply_drafts.items', $drafts);
            $planner = app(GrowthActionPlanner::class);
            $measurement = app(LocalVisibilityService::class)->currentMeasurement((array) $report->search_visibility);
            $posts = count($presentation['post_drafts']);
            $presentation['growth_plan'] = $this->growthPlan($report,
                // Plans written before counts were enforced are rebuilt from the same actions.
                (int) data_get($report->management_plan, '0.prompt_version', 0) < GrowthActionPlanner::PROMPT_VERSION
                    ? $planner->deterministicPlan($business, (array) $presentation['prepared_work'], $measurement, $report->observed_at, $posts)
                    : $planner->reconcile((array) $report->management_plan, $planner->inventory($business, (array) $presentation['prepared_work'], $measurement, $report->observed_at, $posts)));
        }

        if ($report->audit_mode === 'public') {
            $presentation['growth_plan'] = app(UnifiedGrowthPlan::class)->build($report, (array) $presentation['growth_opportunities'], [
                'states' => $presentation['prepared_states'],
                'reply_drafts' => count($drafts),
                'post_drafts' => count($presentation['post_drafts']),
                'ready' => $presentation['prepared_inventory']['ready'] ?? [],
            ])['weeks'];
        } else {
            $presentation['growth_plan'] = match (true) {
                $isActionPlan => $presentation['growth_plan'],
                $report->audit_mode === 'connected' || $presentation['growth_plan'] === [] => $readiness->growthPlan((array) $presentation['growth_plan'], (array) $presentation['prepared_work']),
                default => $readiness->publicPlan(
                    (array) $presentation['prepared_work'],
                    array_column((array) $presentation['owner_questions'], 'topic'),
                    (int) data_get($report->business_snapshot, 'reviews_activity.unanswered_count', 0),
                ),
            };
        }
        // Plans without an itemised list (earlier formats) render as one block per week.
        $presentation['growth_plan'] = array_map(fn (array $week): array => [...$week, 'actions' => (array) ($week['actions'] ?? [])], $presentation['growth_plan']);
        $presentation['content_overview'] = $evidence->contentOverview($report);
        $presentation['ai_manager_intro'] = self::CAPABILITY_INTRO;
        $presentation['area_leaders'] = array_map(fn (array $leader): array => [...$leader, 'relevance' => $this->commercialRelevance($report, (string) ($leader['category'] ?? '')), 'category' => $this->categoryInEnglish((string) $leader['category'])], (array) $presentation['area_leaders']);
        $presentation['relevance_note'] = 'Businesses are grouped by what the evidence supports. “Direct competitor” and “offering-specific competitor” come from Greplio’s commercial interpretation of each listing, not from the Google category alone. Search-result appearances are shown separately and are not claimed to be competitors. '
            .(collect($presentation['competitors'])->whereNotNull('distance')->isEmpty() ? 'Distances were not recorded for this report.' : '');
        $presentation['content_ideas'] = $evidence->contentIdeas((array) data_get($presentation, 'reviews_activity.insights.positive', []));
        $presentation['freshness'] = $evidence->freshness($report);
        $presentation['methodology'] = $evidence->methodology($report);
        $presentation['headline_limits'] = $evidence->headlineLimits($report);
        $presentation['coverage'] = $evidence->coverage((array) $report->section_analysis);
        $presentation['capability_note'] = PreparedWorkReadiness::APPLY_NOTE;

        // Connected audits keep their own summary until their evidence is mapped.
        if ($report->audit_mode === 'public') {
            $presentation['growth_summary'] = app(UnifiedGrowthPlan::class)->build($report, (array) $presentation['growth_opportunities'], [
                'states' => $presentation['prepared_states'],
                'reply_drafts' => count($drafts),
                'post_drafts' => count($presentation['post_drafts']),
                'ready' => $presentation['prepared_inventory']['ready'] ?? [],
            ])['summary'];
            $presentation['recurring'] = app(RecurringManagementPlan::class)->build($report, [
                'states' => $presentation['prepared_states'],
                'reply_drafts' => count($drafts),
                'post_drafts' => count($presentation['post_drafts']),
            ]);
        }
        $presentation['heatmap_legend'] = $this->heatmapLegend((int) data_get($presentation, 'local_visibility.search_depth', 20));

        foreach (['summary', 'executive_summary', 'thirty_second_summary', 'growth_plan', 'prepared_work', 'opportunities', 'growth_summary', 'recurring'] as $key) {
            $presentation[$key] = $this->scrubReviewPolicy($presentation[$key] ?? null);
        }

        return $this->localize($report, $presentation);
    }

    /**
     * @param  array<int, array<string, mixed>>  $opportunities
     * @return array<int, array<string, mixed>>
     */
    private function sortedOpportunities(array $opportunities): array
    {
        $priority = ['search_relevance' => 0, 'trust_reputation' => 1, 'customer_decision' => 2, 'customer_experience' => 3, 'accuracy' => 4, 'measurement' => 5];

        return collect($opportunities)
            ->sortBy(fn (array $opportunity): array => [
                $priority[$opportunity['impact_category'] ?? 'customer_experience'] ?? 3,
                ($opportunity['requires_confirmation'] ?? false) ? 1 : 0,
            ])
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function buildPresentation(ProspectReport $report): array
    {
        $visibilityService = app(LocalVisibilityService::class);
        $authoritative = $visibilityService->authoritativeScans((array) $report->search_visibility);
        $perKeywordRankings = $visibilityService->perKeywordRankings((array) $report->search_visibility, $authoritative['current']);
        $offeringVisibility = $visibilityService->offeringRanking($report);
        $storedInterpretation = (array) data_get($report->search_visibility, 'ranking_interpretation', []);
        $currentFingerprint = $this->measurementFingerprint($authoritative['current']);
        $storedFingerprint = (string) data_get($storedInterpretation, 'measurement_fingerprint', '');
        $rankingNarrative = ($storedInterpretation['mode'] ?? null) === 'adaptive'
        && filled($storedInterpretation['summary'] ?? null)
        && $storedFingerprint !== ''
        && hash_equals($storedFingerprint, $currentFingerprint)
            ? [
                'summary' => (string) $storedInterpretation['summary'],
                'investigations' => (array) ($storedInterpretation['investigations'] ?? []),
                'opportunities' => (array) ($storedInterpretation['opportunities'] ?? []),
                'mode' => 'adaptive',
            ]
            : $this->rankingNarrative($perKeywordRankings, $offeringVisibility);
        $rankingNarrative['measurement_fingerprint'] = $currentFingerprint;

        return [
            'market' => $this->market($report),
            'area_leaders' => $this->areaLeaders($report),
            'area_target' => $this->areaTarget($report),
            'summary' => $this->customerSummary($report),
            'executive_summary' => $this->executiveSummary($report),
            'thirty_second_summary' => $this->thirtySecondSummary($report),
            'business_overview' => $this->businessOverview($report),
            'v3_headline' => $this->v3Headline($report),
            'ai_manager_features' => $this->aiManagerFeatures(),
            'ai_manager_groups' => $this->aiManagerGroups(),
            'ai_manager_price' => $this->aiManagerPricePerLocation(),
            'ai_manager_trust_statement' => $this->aiManagerTrustStatement(),
            'prepared_work' => $this->sanitizedPreparedWork((array) $report->prepared_work),
            'local_visibility' => $visibilityService->computeForReport($report),
            'ranking_intelligence' => [
                'scan_profile' => $visibilityService->scanProfile((array) $report->business_snapshot),
                'per_keyword' => $perKeywordRankings,
                'offering_visibility' => $offeringVisibility,
                'patterns' => $visibilityService->geographicPatterns((array) $report->search_visibility, $authoritative['current']),
            ],
            'ranking_narrative' => $rankingNarrative,
            'measurement_history' => $this->measurementHistory($authoritative),
            'measurement_comparison' => $this->measurementComparison($authoritative),
            'profile_readiness' => app(ProfileReadinessScore::class)->compute($report),
            'competitors' => $this->competitorRows($report),
            'competitor_intelligence' => $this->competitorIntelligence($report),
            'competitor_stats' => $this->competitorStats($report),
            'reputation' => $this->reputation($report),
            'customer_decision_factors' => $this->customerDecisionFactors($report),
            'opening_hours' => $this->openingHours((array) $report->business_snapshot),
            'tracking_keywords' => $this->trackingKeywords($report),
            'identity_verification' => $this->identityVerification($report),
            'profile_findings' => $this->profileFindings($report),
            'reviews_activity' => $this->reviewsActivity($report),
            'earlier_scans' => $this->earlierScans($report),
            'post_activity' => $this->postActivity($report),
            'ai_search_visibility' => $this->aiSearchVisibility($report),
            'growth_plan' => $this->growthPlan($report),
            'growth_opportunities' => $this->growthOpportunities($report),
            'owner_questions' => $this->ownerQuestions($report),
            'calculator' => $this->calculatorProfile($report),
            'keyword_inventory' => $this->keywordInventory($report),
            'keyword_highlights' => $this->keywordHighlights($report),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function competitorIntelligence(ProspectReport $report): array
    {
        $intelligence = $this->authoritativeIntelligence($report);

        return [
            'summary' => (string) ($intelligence['summary'] ?? ''),
            'strengths' => (array) ($intelligence['strengths'] ?? []),
            'investigations' => (array) ($intelligence['investigations'] ?? []),
            'direct' => (array) ($intelligence['direct'] ?? []),
            'service_specific' => (array) ($intelligence['service_specific'] ?? []),
            'search_result' => (array) ($intelligence['search_result'] ?? []),
            'branches' => (array) ($intelligence['branches'] ?? []),
            'internal' => (array) ($intelligence['internal'] ?? []),
            'co_located' => (array) ($intelligence['co_located'] ?? []),
            'competitors' => (array) ($intelligence['competitors'] ?? []),
            'gaps' => (array) ($intelligence['gaps'] ?? []),
            'gap_opportunities' => (array) ($intelligence['gap_opportunities'] ?? []),
            'unmeasured_offerings' => (array) ($intelligence['unmeasured_offerings'] ?? []),
            'keyword_comparisons' => (array) ($intelligence['keyword_comparisons'] ?? []),
            'profile_comparisons' => (array) ($intelligence['profile_comparisons'] ?? []),
            'measurement_basis' => (array) ($intelligence['measurement_basis'] ?? []),
            'mode' => (string) ($intelligence['mode'] ?? 'deterministic'),
        ];
    }

    public function customerSummary(ProspectReport $report): string
    {
        $summary = trim((string) $report->summary);

        $replacements = [
            'semantic opportunities' => 'meaningful opportunities',
            'semantic opportunity' => 'meaningful opportunity',
            'semantic signals' => 'signals',
            'semantic' => 'meaningful',
            'deterministic findings' => 'findings',
            'deterministic finding' => 'finding',
            'deterministic' => 'evidence-backed',
        ];

        foreach ($replacements as $from => $to) {
            $summary = preg_replace('/\b'.preg_quote($from, '/').'\b/i', $to, $summary) ?? $summary;
        }

        if (trim($summary) === '' || preg_match('/no additional business-specific/i', $summary) === 1) {
            return $this->composedCustomerSummary($report);
        }

        return app(PreparedWorkReadiness::class)->summary(trim($summary), (array) $report->prepared_work, $report->audit_mode === 'connected');
    }

    /**
     * Short, owner-first opening headline derived only from verified current
     * evidence. It never promises customers, rankings or revenue.
     */
    public function v3Headline(ProspectReport $report): string
    {
        $visibility = app(LocalVisibilityService::class)->computeForReport($report);
        $valid = (int) ($visibility['valid_observations'] ?? 0);
        $top3 = (int) ($visibility['top_three_observations'] ?? 0);
        $found = (int) ($visibility['found_observations'] ?? 0);
        $rating = data_get($report->business_snapshot, 'rating');
        $reviews = data_get($report->business_snapshot, 'review_count');
        $category = mb_strtolower(trim((string) Str::before((string) $report->category, '/')), 'UTF-8');
        $category = $category === '' ? 'local business' : $category;
        $name = trim((string) $report->business_name) !== '' ? trim((string) $report->business_name) : 'Your business';

        if ($valid > 0 && $found === 0) {
            return "Nearby customers often don't see {$name} first.";
        }

        if ($valid > 0 && $top3 / $valid < 0.5) {
            return "Customers near you often see other {$category} businesses first.";
        }

        if (is_numeric($rating) && is_numeric($reviews) && (int) $reviews >= 20) {
            return "{$name} is already easy to find and choose nearby.";
        }

        return "Here's how more customers can find and choose {$name}.";
    }

    /**
     * Plain-English Business Overview composed deterministically from the
     * shared business-understanding contract and the immutable report
     * snapshot. HTML and PDF render the same structure without a second AI
     * call.
     *
     * @return array{lead: string, facts: array<int, array<string, mixed>>, customer_reading: array<int, array{label: string, text: string}>, uncertainties: array<int, string>}
     */
    public function businessOverview(ProspectReport $report): array
    {
        $dimensions = (array) data_get($report->business_understanding, 'dimensions', []);

        return [
            'lead' => $this->businessOverviewLead($report, $dimensions),
            'facts' => $this->businessOverviewFacts($report, $dimensions),
            'standout' => $this->businessOverviewStandout($dimensions),
            'customer_reading' => $this->customerReading($dimensions),
            'uncertainties' => $this->businessOverviewUncertainties($report, $dimensions),
        ];
    }

    /**
     * Customer-decision factors compared with verified public evidence for
     * this business. Percentages are survey context, never a forecast for the
     * individual business.
     *
     * @return array<int, array{factor: string, percent: int, what_we_saw: string, status: string}>
     */
    public function customerDecisionFactors(ProspectReport $report): array
    {
        $snapshot = (array) $report->business_snapshot;
        $reputation = $this->reputation($report);
        $competitorReviews = data_get($report->competitor_comparison, 'review_count');
        $competitorRange = null;
        if (is_array($competitorReviews) && (isset($competitorReviews['min']) || isset($competitorReviews['max']))) {
            $min = trim((string) ($competitorReviews['min'] ?? ''));
            $max = trim((string) ($competitorReviews['max'] ?? ''));
            if ($min !== '' || $max !== '') {
                $competitorRange = $min === '' ? $max : ($max === '' ? $min : $min.'–'.$max);
            }
        }
        $rating = $reputation['rating'] ?? null;
        $reviews = $reputation['review_count'] ?? null;
        $phone = trim((string) ($snapshot['phone'] ?? ''));
        $website = trim((string) ($snapshot['website'] ?? ''));
        $address = trim((string) $report->address);
        $contactStatus = $phone !== '' && $website !== '' && $address !== '' ? 'Working for you' : 'Needs your confirmation';

        return [
            [
                'factor' => 'Clear, complete information',
                'percent' => 32,
                'what_we_saw' => $contactStatus === 'Working for you'
                    ? 'Your listing shows an address, phone and website.'
                    : 'Some core details were not visible together, so the owner should confirm the current address, phone or website.',
                'status' => $contactStatus,
            ],
            [
                'factor' => 'The most or best reviews',
                'percent' => 30,
                'what_we_saw' => is_numeric($reviews)
                    ? number_format((int) $reviews).' public review'.((int) $reviews === 1 ? '' : 's').($competitorRange !== null ? ', compared with '.$competitorRange.' among displayed competitors' : '')
                    : 'No review count was available in the public profile.',
                'status' => is_numeric($reviews) && (int) $reviews < 20 ? 'Biggest opportunity' : 'Working for you',
            ],
            [
                'factor' => 'Clear pricing or a deal/offer',
                'percent' => 29,
                'what_we_saw' => 'No public price or offer was visible. That does not mean the pricing is wrong.',
                'status' => 'Not checked yet',
            ],
            [
                'factor' => 'The closest, or able to come to your home',
                'percent' => 27,
                'what_we_saw' => 'Set largely by location and service area. Greplio can check the service area after the owner connects the Google profile.',
                'status' => 'Not checked yet',
            ],
            [
                'factor' => 'The best star rating',
                'percent' => 27,
                'what_we_saw' => is_numeric($rating)
                    ? number_format((float) $rating, 1).' stars from the latest public Google data.'
                    : 'No public rating was available.',
                'status' => is_numeric($rating) && (float) $rating >= 4.5 ? 'Working for you' : 'Opportunity',
            ],
            [
                'factor' => 'The best photos',
                'percent' => 18,
                'what_we_saw' => 'Photos were not compared with competitors in this report.',
                'status' => 'Not assessed',
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $dimensions
     */
    private function businessOverviewLead(ProspectReport $report, array $dimensions): string
    {
        $summary = trim((string) data_get($dimensions, 'summary', ''));

        if ($summary === '') {
            return $this->composedBusinessOverviewLead($report);
        }

        $summary = app(PreparedWorkReadiness::class)->evidenceWording(
            $this->withoutInternalWording($summary),
            $report->audit_mode === 'connected',
        );

        if (mb_strlen($summary) <= 620) {
            return $summary;
        }

        $short = mb_substr($summary, 0, 620);
        $break = max(mb_strrpos($short, '.'), mb_strrpos($short, '!'), mb_strrpos($short, '?'));

        return $break !== false && $break > 220 ? mb_substr($summary, 0, $break + 1) : rtrim($short, ' ,;').'…';
    }

    private function composedBusinessOverviewLead(ProspectReport $report): string
    {
        $name = trim((string) $report->business_name);
        $name = $name !== '' ? $name : 'This business';
        $category = mb_strtolower(trim((string) $report->category));
        $address = trim((string) $report->address);
        $parts = [$name.' is listed on Google'.($category !== '' ? ' as '.(preg_match('/^[aeiou]/', $category) === 1 ? 'an ' : 'a ').$category : '').($address !== '' ? ' at '.$address : '').'.'];
        $services = collect((array) data_get($report->business_snapshot, 'services', []))
            ->map(fn (mixed $service): string => trim((string) (is_array($service) ? ($service['name'] ?? '') : $service)))
            ->filter()
            ->values()
            ->all();

        if ($services !== []) {
            $parts[] = 'The public listing names '.implode(', ', array_slice($services, 0, 4)).'.';
        }

        return implode(' ', $parts);
    }

    /**
     * @param  array<string, mixed>  $dimensions
     * @return array<int, array<string, mixed>>
     */
    private function businessOverviewFacts(ProspectReport $report, array $dimensions): array
    {
        $snapshot = (array) $report->business_snapshot;
        $services = data_get($dimensions, 'services_products.value');
        $servicesText = is_array($services)
            ? implode(', ', array_filter(array_map(fn (mixed $service): string => trim((string) $service), $services)))
            : (is_string($services) ? trim($services) : null);
        $status = fn (string $key, string $fallback = 'unknown'): string => in_array(
            (string) data_get($dimensions, $key.'.status', $fallback),
            ['confirmed_fact', 'observed_evidence', 'hypothesis', 'unknown'],
            true,
        ) ? (string) data_get($dimensions, $key.'.status', $fallback) : $fallback;
        $present = fn (mixed $value): bool => filled($value);

        $facts = [
            ['label' => 'Address', 'value' => $report->address, 'status' => $present($report->address) ? 'observed_evidence' : 'unknown'],
            ['label' => 'Category', 'value' => $report->category, 'status' => $status('category', $present($report->category) ? 'observed_evidence' : 'unknown')],
            ['label' => 'Services and products', 'value' => $servicesText, 'status' => $status('services_products')],
            ['label' => 'Website', 'value' => data_get($snapshot, 'website'), 'status' => $present(data_get($snapshot, 'website')) ? 'observed_evidence' : 'unknown'],
            ['label' => 'Telephone', 'value' => data_get($snapshot, 'phone'), 'status' => $present(data_get($snapshot, 'phone')) ? 'observed_evidence' : 'unknown'],
            ['label' => 'Opening hours', 'value' => $this->openingHours($snapshot), 'status' => $present($this->openingHours($snapshot)) ? 'observed_evidence' : 'unknown'],
        ];

        return array_values(array_filter($facts, fn (array $fact): bool => ! blank($fact['value'])));
    }

    /**
     * @param  array<string, mixed>  $dimensions
     */
    private function businessOverviewStandout(array $dimensions): ?string
    {
        $value = trim((string) data_get($dimensions, 'differentiators.value', ''));

        if ($value === '' || ! in_array(data_get($dimensions, 'differentiators.status'), ['observed_evidence', 'hypothesis'], true)) {
            return null;
        }

        return app(PreparedWorkReadiness::class)->evidenceWording($this->withoutInternalWording($value), false);
    }

    /**
     * @param  array<string, mixed>  $dimensions
     * @return array<int, string>
     */
    private function businessOverviewUncertainties(ProspectReport $report, array $dimensions): array
    {
        return array_slice($this->executiveUncertainties($report, $dimensions), 0, 4);
    }

    /**
     * Structured, plain-language business growth assessment. It is composed
     * deterministically from the immutable report snapshot so HTML and PDF
     * always show the same narrative without a second AI call.
     *
     * @return array{lead: string, strengths: array<int, string>, opportunities: array<int, array{title: string, detail: string}>, customer_reading: array<int, array{label: string, text: string}>, uncertainties: array<int, string>, next: string}
     */
    public function executiveSummary(ProspectReport $report): array
    {
        $dimensions = (array) data_get($report->business_understanding, 'dimensions', []);
        $opportunities = $this->executiveOpportunities($report);

        return [
            'lead' => $this->executiveLead($report, $dimensions),
            'strengths' => $this->executiveStrengths($report),
            'opportunities' => $opportunities,
            'customer_reading' => $this->customerReading($dimensions),
            'uncertainties' => $this->executiveUncertainties($report, $dimensions),
            'next' => $this->executiveNext($report, $opportunities),
        ];
    }

    /**
     * Short, plain-English "Your audit in 30 seconds" narrative composed
     * deterministically from the immutable snapshot. Kept between 60 and
     * 100 words and free of internal terminology.
     */
    public function thirtySecondSummary(ProspectReport $report): string
    {
        $name = trim((string) $report->business_name) !== '' ? trim((string) $report->business_name) : 'your business';
        $competitors = count((array) data_get($report->competitor_comparison, 'competitors', []));
        $visibility = app(LocalVisibilityService::class)->computeForReport($report);
        $sentences = [$competitors > 0
            ? "I looked at how {$name} appears on Google next to {$competitors} other ".($competitors === 1 ? 'business' : 'businesses').' from the same searches.'
            : "I looked at how {$name} appears on Google."];

        if (($reputation = $this->reputationSentence($report)) !== null) {
            $sentences[] = $reputation;
        }

        if (($visibility['valid_observations'] ?? 0) > 0) {
            $sentences[] = ($visibility['found_observations'] ?? 0) > 0
                ? 'On Google Maps you appeared at '.$visibility['found_observations'].' of '.$visibility['valid_observations'].' points I checked around you, and in the top three at '.$visibility['top_three_observations'].'.'
                : 'On Google Maps you were not in the top '.$visibility['search_depth'].' results at any of the '.$visibility['valid_observations'].' points I checked.';
        }

        if (($gap = $this->missingBasics($report)) !== null) {
            $sentences[] = $gap;
        }

        $sentences[] = $this->preparedSentence($report);
        $range = app(ReportEvidence::class)->freshness($report)['evidence_range'];
        $sentences[] = $range === 'date not recorded'
            ? 'Nothing is published without your approval, and this is no promise of rankings or revenue.'
            : 'Nothing is published without your approval. The evidence was collected '.$range.' and is no promise of rankings or revenue.';

        return implode(' ', $sentences);
    }

    /**
     * Rating, volume and what reviewers say, in ordinary sentences.
     */
    private function reputationSentence(ProspectReport $report): ?string
    {
        $rating = data_get($report->business_snapshot, 'rating');
        $reviews = data_get($report->business_snapshot, 'review_count');

        if (! is_numeric($rating) || ! is_numeric($reviews)) {
            return null;
        }

        $insights = (array) data_get($this->reviewsActivity($report), 'insights', []);
        $praise = data_get($insights, 'positive.0.theme');
        $complaint = data_get($insights, 'complaints.0');
        $text = 'Customers give you '.number_format((float) $rating, 1).' out of 5 across '.number_format((int) $reviews).' Google reviews';

        if ($praise === null) {
            return $text.'.';
        }

        $text .= ', and written reviews speak well of the '.mb_strtolower((string) $praise);

        return $complaint === null
            ? $text.'.'
            : $text.'. The main criticism, about '.mb_strtolower((string) $complaint['theme']).', was last written in '.$complaint['last_mentioned'].'.';
    }

    private function missingBasics(ProspectReport $report): ?string
    {
        $snapshot = (array) $report->business_snapshot;
        $missing = array_keys(array_filter([
            'opening hours' => blank($this->openingHours($snapshot)),
            'phone number' => blank($snapshot['phone'] ?? null),
            'website' => blank($snapshot['website'] ?? null),
        ]));

        if ($missing === [] || $report->audit_mode === 'connected') {
            return null;
        }

        return 'The clearest gap is practical: your public listing shows no '.$this->joinList($missing, 'or').', which customers often check before visiting.';
    }

    private function preparedSentence(ProspectReport $report): string
    {
        $market = $this->market($report);
        $evidence = app(ReportEvidence::class);
        $work = $this->withDeterministicPreparedWork($report, $this->sanitizedPreparedWork((array) $report->prepared_work), $market);
        $states = app(PreparedWorkReadiness::class)->artifactStates($work);
        $drafts = count((array) data_get($this->reviewsActivity($report), 'insights.reply_drafts', []));
        $posts = count($evidence->postDrafts($report, $work, (string) $market['code']));
        $items = array_values(array_filter([
            $drafts > 0 ? $drafts.' review reply '.($drafts === 1 ? 'draft' : 'drafts') : null,
            $posts > 0 ? $posts.' Google post '.($posts === 1 ? 'draft' : 'drafts') : null,
            $states['description']['state'] === 'ready_for_approval' ? 'a business description' : null,
            $states['review_invitation']['state'] === 'awaiting_review_link' ? 'a review invitation' : null,
            $states['photo_shot_list']['state'] === 'ready_for_owner' ? 'a photo shot list' : null,
        ]));
        $questions = count($this->ownerQuestions($report));
        $need = $questions > 0 ? ' A few facts from you ('.$questions.' short '.($questions === 1 ? 'question' : 'questions').') unlock the rest.' : '';

        return ($items === [] ? 'I can prepare improvements for your approval.' : 'I have prepared '.$this->joinList($items, 'and').'.').$need;
    }

    /**
     * @param  array<int, string>  $items
     */
    private function joinList(array $items, string $word): string
    {
        return count($items) < 2
            ? (string) ($items[0] ?? '')
            : implode(', ', array_slice($items, 0, -1)).' '.$word.' '.$items[count($items) - 1];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function aiManagerFeatures(): array
    {
        return (array) config('greplio-ai-manager.features', []);
    }

    /**
     * The full approved catalogue grouped by the outcome it delivers. Every
     * feature keeps its own honest availability label.
     *
     * @return array<int, array{title: string, outcome: string, features: array<int, array<string, mixed>>}>
     */
    public function aiManagerGroups(): array
    {
        $groups = [
            ['Get your profile right', 'Your Google profile is complete, accurate and protected.', ['easy_onboarding', 'google_profile_optimization', 'category_optimization', 'service_optimization', 'profile_guard']],
            ['Be found for the right searches', 'Customers searching near you can find and choose you.', ['keyword_research', 'google_maps_rankings', 'competitor_monitoring', 'service_suggestions']],
            ['Stay active on Google', 'Your profile keeps showing fresh, authentic content.', ['google_posts', 'authentic_photo_requests', 'ai_marketing_visuals', 'offers_and_events', 'ai_growth_social_manager']],
            ['Grow your reputation', 'More honest reviews and professional replies.', ['review_collection_page', 'qr_code_print_kit', 'sms_email_review_requests', 'staff_reminders', 'automatic_review_replies', 'negative_review_handling']],
            ['Know what is working', 'You see the results without logging in.', ['monthly_report', 'crm_integrations']],
        ];
        $byId = collect($this->aiManagerFeatures())->keyBy('id');

        return array_values(array_filter(array_map(fn (array $group): array => [
            'title' => $group[0],
            'outcome' => $group[1],
            'features' => array_values(array_filter(array_map(fn (string $id): ?array => $byId[$id] ?? null, $group[2]))),
        ], $groups), fn (array $group): bool => $group['features'] !== []));
    }

    public function aiManagerPricePerLocation(): int
    {
        return (int) config('greplio-ai-manager.pricing_per_location_usd', 99);
    }

    public function aiManagerTrustStatement(): string
    {
        return 'Greplio is designed to keep its recommendations up to date with the latest Google rules and best practices.';
    }

    private function shortStrength(string $strength): string
    {
        $strength = trim($strength);
        $strength = preg_replace('/\s+is set on your Google profile\.?$/i', '', $strength) ?? $strength;
        $strength = preg_replace('/\s+is already appropriate\.?$/i', '', $strength) ?? $strength;

        return mb_strtolower(mb_substr($strength, 0, 1)).mb_substr($strength, 1);
    }

    /**
     * @param  array<int, string>  $items
     */
    private function joinNatural(array $items): string
    {
        $items = array_values(array_filter(array_map('trim', $items), fn (string $item): bool => $item !== ''));

        if (count($items) <= 1) {
            return $items[0] ?? '';
        }

        if (count($items) === 2) {
            return $items[0].' and '.$items[1];
        }

        return implode(', ', array_slice($items, 0, -1)).' and '.$items[count($items) - 1];
    }

    /**
     * @param  array<string, mixed>  $dimensions
     */
    private function executiveLead(ProspectReport $report, array $dimensions): string
    {
        // The AI business-understanding summary is internal analysis. The
        // customer-facing lead is composed from verified facts only.
        $category = mb_strtolower(trim((string) $report->category));
        $address = trim((string) $report->address);
        $median = data_get($report->competitor_comparison, 'review_count.competitor_median');
        $parts = [trim((string) $report->business_name).' is listed on Google'
            .($category !== '' ? ' as '.(preg_match('/^[aeiou]/', $category) === 1 ? 'an ' : 'a ').$category : '')
            .($address !== '' ? ' at '.$address : '').'.'];
        $reputation = $this->reputationSentence($report);

        if ($reputation !== null) {
            $parts[] = $reputation;
        }

        if (is_numeric($median) && (int) $median > (int) data_get($report->business_snapshot, 'review_count', 0)) {
            $parts[] = 'The businesses I compared you with typically have about '.number_format((int) $median).' reviews, so a steady, fair invitation to review is worth building.';
        }

        $gap = $this->missingBasics($report);

        if ($gap !== null) {
            $parts[] = $gap;
        }

        $parts[] = $this->preparedSentence($report);

        return implode(' ', $parts);
    }

    /**
     * The customer-decision reading is surfaced verbatim from the shared
     * understanding, and only when the model marked it as observed evidence or
     * an inference. Unknown dimensions stay hidden rather than being invented.
     *
     * @param  array<string, mixed>  $dimensions
     * @return array<int, array{label: string, text: string}>
     */
    private function customerReading(array $dimensions): array
    {
        $items = [];
        $target = data_get($dimensions, 'target_customers');

        if (is_array($target) && filled($target['value'] ?? null) && in_array($target['status'] ?? null, ['observed_evidence', 'hypothesis'], true)) {
            $items[] = ['label' => 'Who they serve', 'text' => (string) $target['value']];
        }

        $choose = data_get($dimensions, 'how_customers_choose');

        if (is_array($choose) && filled($choose['value'] ?? null) && in_array($choose['status'] ?? null, ['observed_evidence', 'hypothesis'], true)) {
            $items[] = ['label' => 'How customers choose', 'text' => (string) $choose['value']];
        }

        $needs = data_get($dimensions, 'customer_information_needs');

        if (is_array($needs) && is_array($needs['value'] ?? null) && in_array($needs['status'] ?? null, ['observed_evidence', 'hypothesis'], true)) {
            foreach ($needs['value'] as $need) {
                if (is_string($need) && trim($need) !== '') {
                    $items[] = ['label' => 'Customers need to know', 'text' => trim($need)];
                }
            }
        }

        return array_slice($items, 0, 4);
    }

    /**
     * @return array<int, string>
     */
    private function executiveStrengths(ProspectReport $report): array
    {
        // Only public audits are recomposed; connected strengths are already
        // plain statements about authorized data.
        if ($report->audit_mode !== 'public') {
            return array_values(array_slice(array_filter(array_map(fn (mixed $strength): string => trim((string) $strength), (array) $report->strengths)), 0, 5));
        }

        $snapshot = (array) $report->business_snapshot;
        $category = mb_strtolower(trim((string) $report->category));
        $strengths = [];

        if ($category !== '' && filled($report->address)) {
            $strengths[] = 'Customers can see what you are and where to find you: Google lists you as '.(preg_match('/^[aeiou]/', $category) === 1 ? 'an ' : 'a ').$category.' with a full address.';
        }

        foreach (array_slice((array) data_get($this->reviewsActivity($report), 'insights.positive', []), 0, 2) as $theme) {
            $strengths[] = 'Reviewers speak well of the '.mb_strtolower((string) $theme['theme']).($theme['last_mentioned'] ? ' (last mentioned '.$theme['last_mentioned'].').' : '.');
        }

        if (is_numeric($snapshot['review_count'] ?? null) && (int) $snapshot['review_count'] > 0) {
            $strengths[] = 'You already have '.number_format((int) $snapshot['review_count']).' public Google reviews to build on.';
        }

        $visibility = app(LocalVisibilityService::class)->computeForReport($report);

        if (($visibility['valid_observations'] ?? 0) > 0 && $visibility['valid_observations'] <= $visibility['top_three_observations'] * 4) {
            $strengths[] = 'You are in the top three on Google Maps at '.$visibility['top_three_observations'].' of '.$visibility['valid_observations'].' points I checked.';
        }

        $published = array_keys(array_filter([
            'opening hours' => filled($this->openingHours($snapshot)),
            'a phone number' => filled($snapshot['phone'] ?? null),
            'a website' => filled($snapshot['website'] ?? null),
        ]));

        if ($published !== []) {
            $strengths[] = 'Your listing already gives customers '.$this->joinList($published, 'and').'.';
        }

        return array_slice($strengths, 0, 5);
    }

    /**
     * @return array<int, array{title: string, detail: string}>
     */
    private function executiveOpportunities(ProspectReport $report): array
    {
        $growth = $this->growthOpportunities($report);
        $rows = collect([...(array) ($growth['priorities'] ?? []), ...(array) ($growth['prepared'] ?? [])])
            ->unique(fn (array $opportunity): string => (string) ($opportunity['opportunity_key'] ?? $opportunity['title'] ?? ''))
            ->map(fn (array $opportunity): ?array => [
                'title' => trim((string) ($opportunity['title'] ?? '')),
                'detail' => trim((string) ($opportunity['why_it_matters'] ?? $opportunity['summary'] ?? '')),
            ])
            ->filter(fn (?array $opportunity): bool => is_array($opportunity)
                && $opportunity['title'] !== ''
                && $opportunity['detail'] !== '')
            ->take(3)
            ->values()
            ->all();

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $dimensions
     * @return array<int, string>
     */
    private function executiveUncertainties(ProspectReport $report, array $dimensions): array
    {
        $gaps = collect((array) ($dimensions['gaps'] ?? []))
            ->map(fn (mixed $gap): string => trim((string) (is_array($gap) ? ($gap['detail'] ?? '') : $gap)))
            ->map(fn (string $gap): string => $this->withoutInternalWording($gap))
            ->filter(fn (string $gap): bool => $gap !== '')
            ->take(4);

        if ($report->audit_mode === 'public' && blank(data_get($report->business_snapshot, 'website'))) {
            $gaps = collect(array_filter([
                blank(data_get($report->business_snapshot, 'description')) ? 'Whether you have a business description: public data often leaves it out.' : null,
                blank(data_get($report->business_snapshot, 'services')) ? 'What you offer today: nothing public lists it, so I have not described it.' : null,
            ]));
        }

        $limitations = collect(app(ReportEvidence::class)->headlineLimits($report));

        return $gaps->merge($limitations)
            ->map(fn (string $text): string => app(PreparedWorkReadiness::class)->evidenceWording($text, $report->audit_mode === 'connected'))
            ->unique()
            ->take(5)
            ->values()
            ->all();
    }

    /**
     * Stored AI notes can name data structures. The one useful pattern is put
     * into plain English; any other sentence that does so is left out.
     */
    private function withoutInternalWording(string $text): string
    {
        $text = (string) preg_replace('/\s*\([^)]*\bprovider\b[^)]*\)/i', '', $text);
        $text = (string) preg_replace("/The provider's public observation returns an explicit(?:ly)? empty '([a-z ]+)' array/i", 'The public listing shows no $1', $text);
        $text = (string) preg_replace('/\s*\(explicit(?:ly)? (?:empty|unset)[^)]*\)/i', '', $text);
        $sentences = preg_split('/(?<=[.!?])\s+/u', $text) ?: [];

        return trim(implode(' ', array_filter($sentences, fn (string $sentence): bool => preg_match("/\bprovider's\b|\barray\b|\bpayload\b|\bcapability\b|\b[a-z]+_[a-z_]+\b/", $sentence) !== 1)));
    }

    /**
     * @param  array<int, array{title: string, detail: string}>  $opportunities
     */
    private function executiveNext(ProspectReport $report, array $opportunities): string
    {
        if ($opportunities === []) {
            return 'No material weakness was verified, so Greplio would focus on monitoring rather than inventing changes.';
        }

        $first = collect((array) data_get($this->growthOpportunities($report), 'priorities.0'))->first();

        if (is_array($first) && filled($first['title'] ?? null) && filled($first['recommended_improvement'] ?? null)) {
            $action = trim((string) $first['recommended_improvement']);
            $action = mb_strtolower(mb_substr($action, 0, 1)).mb_substr($action, 1);

            return 'Start with “'.trim((string) $first['title']).'”: '.$action;
        }

        $preparedCount = collect((array) $report->prepared_work)->filter(
            fn (mixed $value, string $key): bool => in_array($key, ['description', 'services', 'google_posts', 'photo_shot_list'], true)
                && filled($value),
        )->count();

        if ($preparedCount > 0) {
            return 'Answer the questions under “What I need from you”. I prepare each change for your approval, and you publish approved changes on Google yourself.';
        }

        return 'Greplio can prepare these improvements as soon as the missing details are confirmed.';
    }

    private function composedCustomerSummary(ProspectReport $report): string
    {
        $name = trim((string) $report->business_name);
        $name = $name !== '' ? $name : 'this business';
        $opportunities = collect((array) $report->opportunities)->count();

        if ($opportunities === 0) {
            return "I reviewed the available evidence for {$name} and did not identify a material weakness that is supported by that evidence.";
        }

        return "I reviewed the available evidence for {$name} and found ".$opportunities.' evidence-backed improvement(s) worth your attention.';
    }

    /**
     * @param  array<string, mixed>  $businessSnapshot
     */
    public function openingHours(array $businessSnapshot): ?string
    {
        $hours = data_get($businessSnapshot, 'work_hours');

        if (! is_array($hours) || $hours === []) {
            return null;
        }

        if (isset($hours['periods']) && is_array($hours['periods'])) {
            return $this->openingHoursFromPeriods($hours['periods']);
        }

        $dayOrder = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];
        $parts = [];

        foreach ($dayOrder as $day) {
            if (! array_key_exists($day, $hours)) {
                continue;
            }

            $intervals = data_get($hours, $day);

            if ($intervals === null) {
                continue;
            }

            $intervals = (array) $intervals;

            if ($intervals === []) {
                $parts[] = ucfirst($day).': closed';

                continue;
            }

            $times = collect($intervals)
                ->map(function ($interval): ?string {
                    $open = data_get($interval, 'open');
                    $close = data_get($interval, 'close');

                    if (! is_array($open) || ! is_array($close)) {
                        return null;
                    }

                    return $this->formatHour($open).'–'.$this->formatHour($close);
                })
                ->filter()
                ->all();

            $parts[] = ucfirst($day).': '.($times === [] ? 'closed' : implode(', ', $times));
        }

        return $parts === [] ? null : implode(' · ', $parts);
    }

    /**
     * Google Business Profile `regularHours.periods` shape:
     * [openDay, closeDay, openTime{hours,minutes}, closeTime{hours,minutes}].
     *
     * @param  array<int, array<string, mixed>>  $periods
     */
    private function openingHoursFromPeriods(array $periods): ?string
    {
        $dayOrder = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];
        $byDay = [];

        foreach ($periods as $period) {
            if (! is_array($period)) {
                continue;
            }

            $openDay = strtolower((string) ($period['openDay'] ?? ''));
            $closeDay = strtolower((string) ($period['closeDay'] ?? ''));
            $open = $this->periodTime($period['openTime'] ?? null);
            $close = $this->periodTime($period['closeTime'] ?? null);

            if (! in_array($openDay, $dayOrder, true) || $open === null || $close === null) {
                continue;
            }

            $day = $openDay === $closeDay ? $openDay : $openDay;
            $interval = $open === '00:00' && $close === '23:59'
                ? '24 hours'
                : $open.'–'.$close;
            $byDay[$day][] = $interval;
        }

        $parts = [];

        foreach ($dayOrder as $day) {
            if (isset($byDay[$day])) {
                $parts[] = ucfirst($day).': '.implode(', ', array_unique($byDay[$day]));
            } else {
                $parts[] = ucfirst($day).': closed';
            }
        }

        return $parts === [] ? null : implode(' · ', $parts);
    }

    /**
     * @param  array<string, mixed>|null  $time
     */
    private function periodTime(?array $time): ?string
    {
        if (! is_array($time)) {
            return null;
        }

        $hours = (int) ($time['hours'] ?? $time['hour'] ?? 0);
        $minutes = (int) ($time['minutes'] ?? $time['minute'] ?? 0);

        if ($hours === 24 && $minutes === 0) {
            return '23:59';
        }

        return sprintf('%02d:%02d', $hours, $minutes);
    }

    /**
     * @param  array{hour: int, minute: int}  $time
     */
    private function formatHour(array $time): string
    {
        $hour = (int) ($time['hour'] ?? 0);
        $minute = (int) ($time['minute'] ?? 0);

        return sprintf('%02d:%02d', $hour, $minute);
    }

    /**
     * Plain-English reading of one measured grid, composed from the counts only.
     */
    private function heatmapInterpretation(int $valid, int $found, int $topThree, int $topTen, ?int $best, int $depth): string
    {
        if ($valid === 0) {
            return 'No valid measurements were completed for this search, so I am not showing a visibility reading.';
        }

        if ($found === 0) {
            return "Your business did not appear within the top {$depth} results at any of the {$valid} sampled searches. That means it was not found in the sampled results, not that it ranks at a specific low position.";
        }

        $where = $topThree > 0
            ? "It appeared in the top three at {$topThree} of {$valid} sampled searches"
            : "It was found at {$found} of {$valid} sampled searches but not in the top three";

        return $where.", with a best observed position of {$best} and {$topTen} of them in the top ten.";
    }

    /**
     * Where the sightings actually were, relative to the business.
     *
     * @param  array<int, mixed>  $points
     * @param  array<string, mixed>  $scan
     */
    private function foundPattern(array $points, int $columns, int $rows, array $scan, bool $metric): string
    {
        $found = array_keys(array_filter($points, fn (mixed $point): bool => is_numeric(data_get($point, 'position'))));

        if ($found === [] || $columns % 2 === 0 || $rows % 2 === 0 || ! is_numeric($scan['radius_meters'] ?? null)) {
            return '';
        }

        $step = ((float) $scan['radius_meters']) * 2 / ($columns - 1);
        $offsets = collect($found)->map(fn (int $index): array => [
            'east' => ($index % $columns - intdiv($columns, 2)) * $step,
            'north' => (intdiv($rows, 2) - intdiv($index, $columns)) * $step,
        ]);
        $furthest = $offsets->max(fn (array $offset): float => hypot($offset['east'], $offset['north']));
        $distance = $metric ? round($furthest, -1).' m' : number_format($furthest / 1609.344, 1).' miles';

        if (count($found) === 1) {
            if ($furthest < $step / 2) {
                return 'The only sighting was at the point on your own location; none of the surrounding points showed you.';
            }

            $offset = $offsets->first();
            $direction = trim(($offset['north'] > 0 ? 'north' : ($offset['north'] < 0 ? 'south' : '')).($offset['east'] > 0 ? 'east' : ($offset['east'] < 0 ? 'west' : '')));

            return "The only sighting was about {$distance} {$direction} of your business.";
        }

        return "All sightings were within about {$distance} of your business.";
    }

    /**
     * One canonical heatmap matrix shared by the HTML and PDF reports. Rows run
     * north to south and columns west to east. Only valid observations carry a
     * rank; unavailable observations stay neutral and never count as ranks.
     *
     * @param  array<string, mixed>  $scan
     * @return array<string, mixed>|null
     */
    /**
     * Colour swatches that match the heatmap cells exactly, with the sampled depth.
     *
     * @return array<int, array{bg: string, fg: string, sample: string, label: string}>
     */
    public function heatmapLegend(int $depth): array
    {
        $depth = max(10, $depth);

        return [
            ['bg' => '#15803d', 'fg' => '#ffffff', 'sample' => '1–3', 'label' => 'Excellent visibility (positions 1–3)'],
            ['bg' => '#b45309', 'fg' => '#ffffff', 'sample' => '4–10', 'label' => 'Good visibility (positions 4–10)'],
            ['bg' => '#475569', 'fg' => '#ffffff', 'sample' => '11+', 'label' => 'Limited visibility (positions 11–'.$depth.')'],
            ['bg' => '#e2e8f0', 'fg' => '#334155', 'sample' => $depth.'+', 'label' => 'Not found within the sampled top '.$depth.' (not an exact position)'],
            ['bg' => '#ffffff', 'fg' => '#475569', 'sample' => '–', 'label' => 'Not measured'],
        ];
    }

    public function heatmapMatrix(array $scan, bool $metric = false): ?array
    {
        $points = array_values((array) ($scan['points'] ?? []));
        $columns = (int) data_get($scan, 'grid.columns', 0);
        $rowsCount = (int) data_get($scan, 'grid.rows', 0);

        if ($columns < 2 || $rowsCount < 2 || count($points) !== $columns * $rowsCount) {
            return null;
        }

        $depth = max(10, (int) (data_get($points, '0.depth') ?: config('services.prospect_intelligence.geo_scan_max_depth', 20)));
        $cells = [];
        $valid = $unavailable = $topThree = $topTen = 0;
        $found = [];

        foreach ($points as $point) {
            $point = (array) $point;
            $position = $point['position'] ?? null;

            if (($point['status'] ?? null) === 'provider_failure') {
                $unavailable++;
                $cells[] = ['label' => '–', 'bg' => '#ffffff', 'fg' => '#475569', 'title' => 'Not measured', 'center' => false];

                continue;
            }

            $valid++;

            if (is_numeric($position)) {
                $rank = (int) $position;
                $found[] = $rank;
                $topThree += $rank <= 3 ? 1 : 0;
                $topTen += $rank <= 10 ? 1 : 0;
                [$bg, $fg] = match (true) {
                    $rank <= 3 => ['#15803d', '#ffffff'],
                    $rank <= 10 => ['#b45309', '#ffffff'],
                    default => ['#475569', '#ffffff'],
                };
                $cells[] = ['label' => (string) $rank, 'bg' => $bg, 'fg' => $fg, 'title' => 'Position '.$rank, 'center' => false];

                continue;
            }

            $cells[] = ['label' => $depth.'+', 'bg' => '#e2e8f0', 'fg' => '#334155', 'title' => 'Not found within the sampled top '.$depth.' (not a measured position)', 'center' => false];
        }

        if ($columns % 2 === 1 && $rowsCount % 2 === 1) {
            $centre = intdiv($rowsCount, 2) * $columns + intdiv($columns, 2);
            $cells[$centre]['center'] = true;
            $cells[$centre]['title'] .= ' (your business location)';
        }

        return [
            'rows' => array_chunk($cells, $columns),
            'total' => count($points),
            'valid' => $valid,
            'unavailable' => $unavailable,
            'top_three' => $topThree,
            'top_ten' => $topTen,
            'found' => count($found),
            'best_position' => $found === [] ? null : min($found),
            'average_found' => $found === [] ? null : round(array_sum($found) / count($found), 2),
            'interpretation' => trim($this->heatmapInterpretation($valid, count($found), $topThree, $topTen, $found === [] ? null : min($found), $depth)
                .' '.$this->foundPattern($points, $columns, $rowsCount, $scan, $metric)),
            'spacing' => is_numeric($scan['radius_meters'] ?? null)
                ? ($metric ? round(((float) $scan['radius_meters']) * 2 / ($columns - 1)).' m between points' : number_format(((float) $scan['radius_meters']) * 2 / ($columns - 1) / 1609.344, 2).' miles between points')
                : null,
            'keyword' => (string) ($scan['keyword'] ?? ''),
            'observed_at' => (string) ($scan['observed_at'] ?? ''),
            'depth' => $depth,
            'columns' => $columns,
            'extent' => is_numeric($scan['radius_meters'] ?? null)
                ? ($metric
                    ? number_format(((float) $scan['radius_meters']) * 2 / 1000, 1).' km wide'
                    : number_format(((float) $scan['radius_meters']) * 2 / 1609.344, 1).' miles wide')
                : null,
        ];
    }

    /**
     * @param  array<string, mixed>  $executive  Already localized executive summary.
     */
    private function romanianThirtySecondSummary(ProspectReport $report, array $executive): string
    {
        $name = trim((string) $report->business_name) !== '' ? trim((string) $report->business_name) : 'afacerea ta';
        $category = trim((string) $report->category);
        $identity = $category !== '' ? "Aceasta este o analiză rapidă a {$name}, {$category}." : "Aceasta este o analiză rapidă a {$name}.";
        $strengths = array_values((array) ($executive['strengths'] ?? []));
        $topics = array_values(array_map(fn ($opportunity): string => (string) ($opportunity['title'] ?? ''), (array) ($executive['opportunities'] ?? [])));
        $works = $strengths !== []
            ? 'Fișa ta acoperă deja câteva elemente de bază importante, inclusiv: '.rtrim(mb_strtolower(mb_substr((string) $strengths[0], 0, 1)).mb_substr((string) $strengths[0], 1), '.').'.'
            : 'Fișei tale îi lipsesc câteva elemente de bază importante pe care le caută clienții.';
        $topics = array_slice(array_filter($topics), 0, 3);
        $improve = $topics !== []
            ? 'Cele mai clare zone de îmbunătățit sunt: '.implode('; ', $topics).'.'
            : 'Dovezile analizate nu susțin nicio lacună urgentă.';

        return trim("{$identity} {$works} {$improve} Greplio poate pregăti aceste îmbunătățiri, îți explică clar pașii și le aplică doar după ce aprobi. Acest audit este o imagine a ceea ce este vizibil astăzi, nu o promisiune de clasamente sau venituri viitoare.");
    }

    /**
     * Translates deterministic English sentences for non-English markets. User
     * content (reviews, posts, competitor and business names) is never touched.
     *
     * @param  array<string, mixed>  $presentation
     * @return array<string, mixed>
     */
    private function localize(ProspectReport $report, array $presentation): array
    {
        $presentation['l10n'] = [];

        if (config('services.prospect_intelligence.report_language', 'en') === 'en' || $presentation['market']['code'] !== 'RO') {
            return $presentation;
        }

        $keys = ['summary', 'executive_summary', 'thirty_second_summary', 'ai_manager_features', 'ai_manager_trust_statement', 'local_visibility', 'profile_readiness', 'tracking_keywords', 'ai_search_visibility', 'growth_plan', 'growth_summary', 'recurring'];
        $texts = [];
        $collect = function (mixed $value) use (&$collect, &$texts): void {
            if (is_string($value)) {
                $texts[] = $value;
            } elseif (is_array($value)) {
                array_walk($value, fn ($item) => $collect($item));
            }
        };

        foreach ($keys as $key) {
            $collect($presentation[$key] ?? null);
        }

        $collect((array) $report->strengths);
        $collect((array) $report->limitations);

        foreach ((array) $report->opportunities as $opportunity) {
            $collect(Arr::only((array) $opportunity, ['title', 'observed', 'comparison', 'why_it_matters', 'improvement', 'greplio_can_help']));
        }

        foreach (['acquisition_keywords', 'informational_topics', 'candidate_services'] as $group) {
            foreach ((array) data_get($report->search_demand, $group, []) as $item) {
                $collect($item['why_it_matters'] ?? null);
            }
        }

        $collect((array) data_get($report->search_demand, 'limitations', []));
        $map = app(ReportLocalizer::class)->translateMany($texts, 'RO');
        $replace = function (mixed $value) use (&$replace, $map): mixed {
            if (is_string($value)) {
                return $map[$value] ?? $value;
            }

            return is_array($value) ? array_map(fn ($item) => $replace($item), $value) : $value;
        };

        foreach ($keys as $key) {
            if (array_key_exists($key, $presentation)) {
                $presentation[$key] = $replace($presentation[$key]);
            }
        }

        if (is_string($presentation['opening_hours'] ?? null)) {
            $presentation['opening_hours'] = strtr($presentation['opening_hours'], ['Monday' => 'Luni', 'Tuesday' => 'Marți', 'Wednesday' => 'Miercuri', 'Thursday' => 'Joi', 'Friday' => 'Vineri', 'Saturday' => 'Sâmbătă', 'Sunday' => 'Duminică', 'closed' => 'închis', 'Closed' => 'Închis']);
        }

        $presentation['thirty_second_summary'] = $this->romanianThirtySecondSummary($report, (array) $presentation['executive_summary']);
        $presentation['l10n'] = $map;

        return $presentation;
    }

    /**
     * Businesses that lead the measured area, merged across every tracked
     * search. Shares are calculated from valid observations only.
     *
     * Every business named in an interpretation is listed: the top rows plus
     * every tied top-three and top-ten leader.
     *
     * @return array<int, array{name: string, rating: float|null, review_count: int|null, top_three_share: int, top_ten_share: int}>
     */
    public function areaLeaders(ProspectReport $report, int $limit = 5): array
    {
        $scans = collect(app(LocalVisibilityService::class)->headlineScans($report));
        $validCells = $this->validCellCount($scans);

        if ($validCells === 0) {
            return [];
        }

        $merged = [];

        foreach ($scans as $scan) {
            foreach ((array) data_get($scan, 'competitors', []) as $competitor) {
                // Scans without a measurement version also stored paid ads, which
                // carry no listing identifier and no category.
                if (data_get($scan, 'request.measurement_version') === null && blank($competitor['place_id'] ?? null) && blank($competitor['category'] ?? null)) {
                    continue;
                }

                $key = $this->competitorKey((array) $competitor);
                $merged[$key] ??= ['name' => (string) ($competitor['name'] ?? ''), 'category' => (string) ($competitor['category'] ?? ''), 'rating' => $competitor['rating'] ?? null, 'review_count' => $competitor['review_count'] ?? null, 'top_three_cells' => 0, 'top_ten_cells' => 0, 'valid_cells' => 0];
                $merged[$key]['top_three_cells'] += (int) ($competitor['top_three_cells'] ?? 0);
                $merged[$key]['top_ten_cells'] += (int) ($competitor['top_ten_cells'] ?? 0);
                $merged[$key]['valid_cells'] = $validCells;
            }
        }

        return collect($merged)
            ->filter(fn (array $competitor): bool => $competitor['name'] !== '' && $competitor['valid_cells'] > 0 && $competitor['top_ten_cells'] > 0)
            ->sortByDesc(fn (array $competitor): int => $competitor['top_three_cells'] * 1000 + $competitor['top_ten_cells'])
            ->values()
            ->pipe(function (Collection $ranked) use ($limit): Collection {
                $bestThree = $ranked->max('top_three_cells');
                $bestTen = $ranked->max('top_ten_cells');

                return $ranked->filter(fn (array $competitor, int $index): bool => $index < $limit
                    || ($bestThree > 0 && $competitor['top_three_cells'] === $bestThree)
                    || $competitor['top_ten_cells'] === $bestTen);
            })
            ->map(fn (array $competitor): array => [
                'name' => $competitor['name'],
                'category' => $competitor['category'] !== '' ? $competitor['category'] : 'Not listed',
                'rating' => $competitor['rating'],
                'review_count' => $competitor['review_count'],
                'top_three' => $competitor['top_three_cells'].' of '.$competitor['valid_cells'],
                'top_ten' => $competitor['top_ten_cells'].' of '.$competitor['valid_cells'],
                'top_three_share' => (int) round(100 * $competitor['top_three_cells'] / $competitor['valid_cells']),
                'top_ten_share' => (int) round(100 * $competitor['top_ten_cells'] / $competitor['valid_cells']),
            ])
            ->values()
            ->all();
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $scans
     */
    private function validCellCount(Collection $scans): int
    {
        return $scans->sum(fn (array $scan): int => collect((array) data_get($scan, 'points', []))
            ->filter(fn (array $point): bool => ($point['status'] ?? null) !== 'provider_failure')
            ->count());
    }

    /**
     * @param  array<string, mixed>  $competitor
     */
    private function competitorKey(array $competitor): string
    {
        return filled($competitor['place_id'] ?? null)
            ? 'p:'.$competitor['place_id']
            : 'n:'.mb_strtolower(trim((string) ($competitor['name'] ?? '')), 'UTF-8');
    }

    /**
     * The audited business measured over the same points as the businesses it
     * is compared with.
     *
     * @return array{name: string, rating: mixed, review_count: mixed, top_three_share: int, top_ten_share: int}|null
     */
    public function areaTarget(ProspectReport $report): ?array
    {
        $scans = app(LocalVisibilityService::class)->headlineScans($report);
        $points = collect($scans)
            ->flatMap(fn (array $scan): array => (array) ($scan['points'] ?? []))
            ->filter(fn (array $point): bool => ($point['status'] ?? null) !== 'provider_failure');

        if ($points->isEmpty()) {
            return null;
        }

        $within = fn (int $limit): int => (int) round(100 * $points->filter(fn (array $point): bool => is_numeric($point['position'] ?? null) && (int) $point['position'] <= $limit)->count() / $points->count());

        $count = fn (int $limit): int => $points->filter(fn (array $point): bool => is_numeric($point['position'] ?? null) && (int) $point['position'] <= $limit)->count();

        return [
            'name' => (string) ($report->business_name ?: data_get($report->business_snapshot, 'business_name', 'Your business')),
            'category' => (string) ($report->category ?: 'Not listed'),
            'top_three' => $count(3).' of '.$points->count(),
            'top_ten' => $count(10).' of '.$points->count(),
            'rating' => data_get($report->business_snapshot, 'rating'),
            'review_count' => data_get($report->business_snapshot, 'review_count'),
            'top_three_share' => $within(3),
            'top_ten_share' => $within(10),
        ];
    }

    /**
     * Neutral, policy-safe prepared work. Sentiment-selective review
     * solicitation is removed from customer-facing output but historical
     * evidence is never rewritten in the database.
     *
     * @param  array<string, mixed>  $preparedWork
     * @return array<string, mixed>
     */
    public function sanitizedPreparedWork(array $preparedWork): array
    {
        if (isset($preparedWork['review_growth_plan']['steps']) && is_array($preparedWork['review_growth_plan']['steps'])) {
            $preparedWork['review_growth_plan']['steps'] = array_values(array_filter(
                $preparedWork['review_growth_plan']['steps'],
                fn ($step): bool => ! $this->isSentimentSelectiveSolicitation((string) $step),
            ));
        }

        if (isset($preparedWork['description']['text'])
            && ($preparedWork['description']['status'] ?? '') === 'needs_confirmation'
            && mb_strlen(trim((string) $preparedWork['description']['text'])) < 250) {
            // A one-line draft built from name and address alone is not useful work.
            $preparedWork['description']['text'] = null;
        }

        if (isset($preparedWork['description']['text'])
            && $this->isLimitationText((string) ($preparedWork['description']['text'] ?? ''))) {
            $preparedWork['description']['text'] = null;
            $preparedWork['description']['status'] = 'needs_confirmation';
        }

        if (isset($preparedWork['description']) && blank($preparedWork['description']['text'] ?? null)) {
            $preparedWork['description']['status'] = 'needs_confirmation';
        }

        return $preparedWork;
    }

    /**
     * Grounded work that needs no invented facts: an authentic photo shot list
     * for the business type and a neutral review invitation. Both are prepared
     * deterministically so sparse profiles still receive concrete work.
     *
     * @param  array<string, mixed>  $preparedWork
     * @param  array<string, mixed>  $market
     * @return array<string, mixed>
     */
    private function withDeterministicPreparedWork(ProspectReport $report, array $preparedWork, array $market): array
    {
        $shots = $this->photoShotList((string) $report->category);
        // A business-type specific list (four items) replaces a generic AI list;
        // the generic fallback only fills a missing one.
        if ($shots !== [] && (count($shots) > 3 || blank($preparedWork['photo_shot_list'] ?? null))) {
            $preparedWork['photo_shot_list'] = $shots;
            $preparedWork['no_material_content'] = false;
        }

        $name = trim((string) $report->business_name);
        $romanian = ($market['code'] ?? 'US') === 'RO';
        $preparedWork['review_invitation'] = [
            'language' => $romanian ? 'Romanian' : 'English',
            'text' => $romanian
                ? "Mulțumim că ați ales {$name}! Dacă aveți un moment, ne-ar ajuta o părere sinceră pe Google: [link către pagina de recenzii]"
                : "Thank you for choosing {$name}! If you have a moment, we would appreciate your honest feedback on Google: [link to your review page]",
            'english' => "Thank you for choosing {$name}. If you have a moment, we would appreciate your honest feedback on Google: [link to your review page]",
            'status' => 'awaiting_review_link',
            'status_label' => 'Awaiting your verified review link',
            'note' => 'Send this neutral invitation to every eligible customer, regardless of how their visit went. It contains no incentive and no suggested rating or wording. It is not ready to send until your verified Google review link replaces the placeholder. Copy your own review link from your Google Business Profile (“Ask for reviews”) and paste it in.',
        ];

        return $preparedWork;
    }

    /**
     * @return array<int, string>
     */
    private function photoShotList(string $category): array
    {
        $lower = mb_strtolower(Str::ascii($category));
        $shots = [
            'Exterior and entrance: Stand across from the door in daylight so the sign and entrance are both visible. Why: customers recognise the place when they arrive.',
            'Main customer area: Photograph the main customer space from the entrance with the lights on and no clutter. Why: shows customers the atmosphere before they visit.',
        ];

        $specific = match (true) {
            (bool) preg_match('/\b(bar|pub|club|lounge|cocktail)\b/', $lower) => [
                'Bar counter (if guests are served at one): Shoot along the counter with the shelves behind it. Why: it shows guests where they order.',
                'Menu (only if you have one): If you have a printed or board menu, photograph it flat and readable. Why: customers decide faster when they can see what you serve.',
            ],
            (bool) preg_match('/restaurant|cafe|coffee|bakery|pizzeria|bistro|diner/', $lower) => [
                'Signature dishes or drinks: Photograph two or three items you actually serve, in natural light. Why: real food photos help customers choose.',
                'Menu (only if you have one): If you have a printed or board menu, photograph it flat and readable. Why: it answers the most common question before customers call.',
            ],
            (bool) preg_match('/dentist|dental|clinic|doctor|medical|physician|orthodont/', $lower) => [
                'Reception and waiting area: Photograph it clean and well lit, without patients visible. Why: reassures new patients before their first visit.',
                'Treatment room: Photograph an empty, tidy room. Why: shows the standard of care and equipment.',
            ],
            (bool) preg_match('/hotel|inn|hostel|motel|lodging|guest house|resort/', $lower) => [
                'A typical room: Photograph the bed and window wall in daylight. Why: room photos drive booking decisions.',
                'Reception or lobby: Photograph the arrival area. Why: it is the first impression guests get.',
            ],
            (bool) preg_match('/salon|barber|spa|beauty|hair|nail|massage/', $lower) => [
                'Styling or treatment area: Photograph the chairs or beds with a tidy station. Why: customers want to see the space they will sit in.',
                'Finished work: Photograph recent results with the client\'s permission. Why: real results are the strongest proof of quality.',
            ],
            (bool) preg_match('/plumb|hvac|electric|roof|contractor|repair|cleaning|landscap|pest|locksmith|moving|painter/', $lower) => [
                'Completed jobs: Photograph recent finished work from two angles. Why: customers hire based on visible results.',
                'Your team and vehicle (only if applicable): If you have a branded vehicle or team on site, photograph them with their agreement. Why: builds trust before a stranger arrives at the door.',
            ],
            default => [
                'What you offer: Photograph the products, work or services customers ask about most. Why: it shows what you actually offer.',
            ],
        };

        return [...$shots, ...$specific];
    }

    private const NEUTRAL_REVIEW_SENTENCE = 'I prepare a neutral review invitation you can send to every eligible customer, regardless of how their visit went; you approve the wording.';

    /**
     * Historical stored text is never rewritten, but customer-facing output
     * never presents a review request that breaks review policy.
     */
    private function scrubReviewPolicy(mixed $value): mixed
    {
        if (is_string($value)) {
            return ReviewPolicyGuard::violates($value) ? self::NEUTRAL_REVIEW_SENTENCE : $value;
        }

        return is_array($value) ? array_map(fn ($item) => $this->scrubReviewPolicy($item), $value) : $value;
    }

    private function isSentimentSelectiveSolicitation(string $text): bool
    {
        return ReviewPolicyGuard::violates($text);
    }

    private function isLimitationText(string $text): bool
    {
        $lower = mb_strtolower($text);
        $markers = [
            'nu sunt furnizate',
            'nu este furnizat',
            'nu există',
            'nu sunt configurate',
            'not provided',
            'not available',
            'missing',
            'no phone',
            'no website',
            'needs confirmation',
            'nu pot fi',
            'detaliile',
            'date validate',
            'validated data',
            'nu am putut',
            'could not be',
            'insufficient',
        ];

        return collect($markers)->contains(fn (string $marker): bool => str_contains($lower, $marker));
    }

    /**
     * @return array<int, array{name: string, rating: string|null, review_count: string|null, top_three_cells: int, top_ten_cells: int, is_subject: bool}>
     */
    private function distanceText(int $meters, string $market): string
    {
        return $market === 'US' ? number_format($meters / 1609.344, 1).' miles away' : number_format($meters / 1000, 1).' km away';
    }

    public function competitorRows(ProspectReport $report): array
    {
        $rating = data_get($report->business_snapshot, 'rating');
        $reviewCount = data_get($report->business_snapshot, 'review_count');
        $visibilityService = app(LocalVisibilityService::class);
        $headlineScans = $visibilityService->headlineScans($report);
        $targetRankings = $visibilityService->perKeywordRankings((array) $report->search_visibility, $headlineScans);
        $cellDenominator = $this->validCellCount(collect($headlineScans));
        $targetTopThree = collect($targetRankings)->sum('top_three');
        $targetTopTen = collect($targetRankings)->sum('top_ten');
        $currentCells = $this->currentCompetitorCells($report);

        $rows = [[
            'name' => (string) $report->business_name,
            'rating' => is_numeric($rating) ? number_format((float) $rating, 1) : null,
            'review_count' => is_numeric($reviewCount) ? number_format((int) $reviewCount) : null,
            'relevance' => null,
            'category' => (string) $report->category,
            'distance' => null,
            'top_three_cells' => (int) $targetTopThree,
            'top_ten_cells' => (int) $targetTopTen,
            'cell_denominator' => $cellDenominator,
            'is_subject' => true,
        ]];

        $intelligence = $this->authoritativeIntelligence($report);
        $authoritative = (array) ($intelligence['competitors'] ?? []);

        if ($authoritative === []) {
            $authoritative = collect(['direct', 'service_specific', 'search_result', 'co_located', 'branch', 'internal'])
                ->flatMap(fn (string $relationship): array => array_map(
                    fn (array $row): array => [...$row, 'relationship' => $relationship],
                    (array) ($intelligence[$relationship] ?? []),
                ))
                ->values()
                ->all();
        }

        foreach ($authoritative as $competitor) {
            $cells = $currentCells[$this->competitorKey((array) $competitor)] ?? null;
            $competitorRating = data_get($competitor, 'rating');
            $competitorReviews = data_get($competitor, 'review_count');
            $rows[] = [
                'name' => (string) ($competitor['name'] ?? 'Unnamed business'),
                'rating' => is_numeric($competitorRating) ? number_format((float) $competitorRating, 1) : null,
                'review_count' => is_numeric($competitorReviews) ? number_format((int) $competitorReviews) : null,
                'relevance' => $this->relationshipLabel((string) ($competitor['relationship'] ?? 'search_result'), (string) ($competitor['relevance'] ?? '')),
                'category' => $this->categoryInEnglish((string) ($competitor['category'] ?? '')),
                'distance' => is_numeric($competitor['distance_meters'] ?? null)
                    ? $this->distanceText((int) $competitor['distance_meters'], $this->market($report)['code'])
                    : null,
                'relationship' => (string) ($competitor['relationship'] ?? 'search_result'),
                'top_three_cells' => (int) ($cells['top_three_cells'] ?? $competitor['top_three_cells'] ?? 0),
                'top_ten_cells' => (int) ($cells['top_ten_cells'] ?? $competitor['top_ten_cells'] ?? 0),
                'cell_denominator' => $cellDenominator,
                'is_subject' => false,
            ];
        }

        return $rows;
    }

    /**
     * Same-scope competitor appearance counts taken only from the current
     * headline scans, never from pooled historical measurements.
     *
     * @return array<string, array{top_three_cells: int, top_ten_cells: int}>
     */
    private function currentCompetitorCells(ProspectReport $report): array
    {
        $cells = [];

        foreach (app(LocalVisibilityService::class)->headlineScans($report) as $scan) {
            foreach ((array) data_get($scan, 'competitors', []) as $competitor) {
                $key = $this->competitorKey((array) $competitor);
                $cells[$key] ??= ['top_three_cells' => 0, 'top_ten_cells' => 0];
                $cells[$key]['top_three_cells'] += (int) ($competitor['top_three_cells'] ?? 0);
                $cells[$key]['top_ten_cells'] += (int) ($competitor['top_ten_cells'] ?? 0);
            }
        }

        return $cells;
    }

    /**
     * Re-apply the deterministic commercial-relevance rules when composing a
     * report. Stored intelligence is the source of truth, but a tightened rule
     * must never leave an old snapshot presenting a contradicted competitor.
     *
     * @return array<string, mixed>
     */
    private function authoritativeIntelligence(ProspectReport $report): array
    {
        $intelligence = (array) ($report->competitor_intelligence ?? []);
        $confirmedOfferings = collect((array) app(LocalVisibilityService::class)->offeringRanking($report)['offerings'] ?? [])
            ->pluck('offering')
            ->all();

        $service = app(CompetitorIntelligenceService::class);
        $businessName = (string) $report->business_name;
        $reconciled = $service->reconcileIntelligence(
            $intelligence,
            $confirmedOfferings,
            $businessName,
        );

        $headlineScans = app(LocalVisibilityService::class)->headlineScans($report);

        if ($headlineScans !== []) {
            $currentVisibility = [
                'geographic' => $headlineScans,
                'search_depth' => (int) data_get($report->search_visibility, 'search_depth', 20),
            ];
            $currentComparisons = $service->keywordComparisons(
                $currentVisibility,
                (array) $report->search_demand,
                $reconciled,
            );
            $reconciled['keyword_comparisons'] = $currentComparisons;
            $reconciled['measurement_basis'] = $service->measurementBasisForScans($headlineScans);
            $reconciled['summary'] = $service->deterministicSummary(
                ['business_name' => $businessName],
                $reconciled,
                (array) ($reconciled['gaps'] ?? []),
                $currentComparisons,
                (array) ($reconciled['profile_comparisons'] ?? []),
            );
        }

        return $reconciled;
    }

    private function relationshipLabel(string $relationship, string $relevance = ''): string
    {
        return match ($relationship) {
            'direct' => 'Direct competitor',
            'service_specific' => $relevance === 'indirect' ? 'Indirect competitor' : 'Offering-specific competitor',
            'branch' => 'Another location of this business',
            'internal' => 'Internal listing',
            'co_located' => 'Same address · ownership not confirmed',
            default => 'Search-result appearance · not a confirmed competitor',
        };
    }

    /**
     * How likely another listing competes for the same visit, from its category
     * only. Names are never used to guess a business model.
     */
    public function commercialRelevance(ProspectReport $report, string $category): string
    {
        $normalise = fn (string $value): string => trim(mb_strtolower(Str::ascii($value)));
        $mine = $normalise((string) $report->category);
        $theirs = $normalise($category);

        if ($theirs === '' || $mine === '') {
            return 'Unknown relevance';
        }

        $families = [
            ['bar', 'pub', 'cocktail bar', 'lounge bar', 'sports bar', 'wine bar', 'brewpub', 'night club', 'beer garden',
                // Google returns category names in the scan's language.
                'bar si rotiserie', 'bar de cocktailuri', 'bar cu profil sportiv', 'bar lounge', 'bar de vinuri', 'berarie', 'club de noapte'],
            ['restaurant', 'bistro', 'pizza restaurant', 'fast food restaurant'],
            ['coffee shop', 'cafe', 'tea house', 'bakery'],
            ['dentist', 'dental clinic', 'cosmetic dentist', 'orthodontist'],
        ];

        // A category says what kind of business this is, not that it sells the
        // same things to the same customers, so it never proves direct competition.
        return match (true) {
            $theirs === $mine => 'Same-category business',
            collect($families)->contains(fn (array $family): bool => in_array($mine, $family, true) && in_array($theirs, $family, true)) => 'Related category: potential competitor',
            default => 'Search-result competitor',
        };
    }

    /**
     * Google returns category names in the language of the search. The stored
     * value is kept; only what the reader sees is in English.
     */
    public function categoryInEnglish(string $category): string
    {
        return [
            'bar si rotiserie' => 'Bar and grill',
            'bar de cocktailuri' => 'Cocktail bar',
            'bar cu profil sportiv' => 'Sports bar',
            'bar lounge' => 'Lounge bar',
            'bar de vinuri' => 'Wine bar',
            'berarie' => 'Beer hall',
            'cafenea' => 'Café',
            'club de noapte' => 'Night club',
            'restaurant cu bar' => 'Restaurant with bar',
            'pizzerie' => 'Pizza restaurant',
        ][trim(mb_strtolower(Str::ascii($category)))] ?? $category;
    }

    /**
     * Complete keyword research inventory. Every row says whether demand is
     * measured, never shows unknown demand as zero and never presents an AI
     * candidate phrase as a measured popular search.
     *
     * @return array{rows: array<int, array<string, mixed>>, rejected: array<int, array{keyword: string, reason: string}>, scanned: array<int, array<string, mixed>>}
     */
    public function keywordInventory(ProspectReport $report): array
    {
        $taxonomy = app(QueryTaxonomy::class);
        $business = (array) $report->business_snapshot;
        $locality = app(QueryTaxonomy::class)->city((string) $report->address);
        $demand = $taxonomy->reassess((array) $report->search_demand, $business, $locality);
        $scopes = ['neighbourhood' => 'Neighbourhood or street search', 'city' => 'City-wide search', 'proximity' => 'Near-me search', 'category' => 'Category search'];
        $tracked = collect((array) ($demand['geo_tracking_candidates'] ?? []))
            ->map(fn ($c): string => mb_strtolower(trim((string) ($c['keyword'] ?? ''))))
            ->filter()
            ->all();
        $measured = [];
        $future = collect((array) ($demand['future_tracking_candidates'] ?? []))
            ->map(fn ($c): string => trim((string) ($c['keyword'] ?? '')))
            ->filter()
            ->values();
        $futureIds = $future->map(fn (string $term): string => mb_strtolower($term))->all();

        foreach ((array) data_get($report->search_visibility, 'geographic', []) as $scan) {
            $points = collect((array) ($scan['points'] ?? []));
            $valid = $points->filter(fn ($p): bool => ($p['status'] ?? null) !== 'provider_failure');
            $found = $valid->filter(fn ($p): bool => is_numeric($p['position'] ?? null))->pluck('position')->map(fn ($v): int => (int) $v);
            $measured[mb_strtolower(trim((string) ($scan['keyword'] ?? '')))] = [
                'keyword' => (string) ($scan['keyword'] ?? ''),
                'valid' => $valid->count(),
                'found' => $found->count(),
                'best' => $found->isEmpty() ? null : $found->min(),
                'observed_at' => (string) ($scan['observed_at'] ?? ''),
            ];
        }

        $groups = [
            'acquisition_keywords' => 'Customer search',
            'informational_topics' => 'Customer question',
            'candidate_services' => 'Service to confirm',
            'own_brand_keywords' => 'Your business name',
        ];
        $rows = [];
        $seen = [];

        foreach ($groups as $key => $label) {
            foreach ((array) ($demand[$key] ?? []) as $item) {
                $keyword = trim((string) ($item['keyword'] ?? ''));
                $id = mb_strtolower($keyword);

                if ($keyword === '' || isset($seen[$id])) {
                    continue;
                }

                $seen[$id] = true;
                $local = is_numeric($item['search_volume_local'] ?? null) ? (int) $item['search_volume_local'] : null;
                $national = is_numeric($item['search_volume_national'] ?? null) ? (int) $item['search_volume_national'] : null;
                $brand = $key === 'own_brand_keywords';
                $scope = $taxonomy->scope($keyword, $business, $locality);
                $rows[] = [
                    'kind' => match (true) {
                        $brand => 'Branded search',
                        $key === 'informational_topics' => 'Information search',
                        $key === 'candidate_services' => $taxonomy->namesAVenueType($keyword) ? 'Type of venue or experience to confirm' : 'Offering to confirm',
                        ($item['query_type'] ?? null) === QueryTaxonomy::OFFERING => 'Search for a verified offering',
                        default => ['neighbourhood' => 'Neighbourhood search', 'city' => 'City-wide search', 'proximity' => 'Near-me search', 'category' => 'Category search'][$scope],
                    },
                    'group' => $label,
                    'scope' => $brand ? 'Search for your name' : $scopes[$scope],
                    'keyword' => $keyword,
                    'meaning' => $brand
                        ? 'People searching for your business by name. They already know you, so this is not new-customer discovery.'
                        : ($key === 'informational_topics'
                            ? ($this->preferredWhyItMatters((array) $item, $keyword, $report) ?? 'Someone looking for information, such as opening times or prices, before choosing where to go.')
                            : $this->customerNeed($keyword, $report, (array) $item, $key === 'candidate_services')),
                    'intent' => $this->presentedIntent((array) $item, $report, $key),
                    'local_volume' => $local,
                    'national_volume' => $national,
                    'demand_note' => $local === null && $national === null ? 'Search demand not available' : null,
                    'status' => isset($measured[$id]) ? 'Measured on Google Maps' : (in_array($id, $tracked, true) ? 'Selected for tracking' : ($key === 'candidate_services' ? 'Needs your confirmation' : (in_array($id, $futureIds, true) ? 'Candidate for the next measurement' : (($item['added_from_listing'] ?? false) ? 'Added from your business name; not researched' : ($local !== null || $national !== null ? 'Provider demand estimate' : 'Suggested wording, no demand data'))))),
                    'measured' => $measured[$id] ?? null,
                    'evidence' => $local !== null || $national !== null ? 'Provider-observed demand estimate' : 'Relevant to your category and area; no demand data',
                ];
            }
        }

        // "Not assessed" is never presented as "not relevant".
        $unassessed = ['classification_set_limit', 'ai_classification_missing', 'ai_classification_unavailable', 'duplicate_classification_id'];
        $reasons = [
            'unrelated' => 'unrelated to your business', 'classification_set_limit' => 'research limit', 'ai_classification_missing' => 'no assessment returned',
            'ai_classification_unavailable' => 'assessment unavailable', 'competitor_brand' => 'another business', 'duplicate_wording' => 'same wording as a listed search',
        ];
        // A term naming a business seen in the sampled results is that business,
        // whatever the classifier called it.
        $compact = fn (string $text): string => (string) preg_replace('/[^a-z0-9]+/', '', Str::lower(Str::ascii($text)));
        $seenBusinesses = collect((array) data_get($report->competitor_comparison, 'competitors', []))
            ->concat(collect((array) data_get($report->search_visibility, 'geographic', []))->flatMap(fn (array $scan): array => (array) ($scan['competitors'] ?? [])))
            ->map(fn (mixed $row): string => $compact((string) data_get($row, 'name')))
            ->filter()
            ->unique();
        $namesBusiness = function (string $keyword) use ($compact, $seenBusinesses, $locality): bool {
            $term = str_replace($compact($locality), '', $compact($keyword));

            return mb_strlen($term) >= 8 && $seenBusinesses->contains(fn (string $name): bool => str_contains($name, $term));
        };
        $rejected = collect([...(array) ($demand['rejected_candidates'] ?? []), ...array_map(fn (mixed $row): array => [...(array) $row, 'reason' => 'competitor_brand'], (array) ($demand['competitor_brand_keywords'] ?? []))])
            ->map(function (mixed $item) use ($unassessed, $reasons, $namesBusiness): array {
                $reason = (string) ($item['reason'] ?? $item['classification'] ?? 'unrelated');

                if ($reason === 'unrelated' && $namesBusiness((string) ($item['keyword'] ?? ''))) {
                    $reason = 'competitor_brand';
                }

                return [
                    'keyword' => (string) ($item['keyword'] ?? ''),
                    'group' => match (true) {
                        in_array($reason, $unassessed, true) => 'Not assessed',
                        $reason === 'competitor_brand' => 'Other business names',
                        default => 'Set aside as not relevant',
                    },
                    'reason' => $reasons[$reason] ?? str_replace('_', ' ', $reason),
                ];
            })
            ->filter(fn (array $row): bool => $row['keyword'] !== '')
            ->unique(fn (array $row): string => mb_strtolower($row['keyword']))
            ->values()
            ->all();

        $note = null;

        if ($future->isNotEmpty() && $measured !== []) {
            $scan = array_values($measured)[0];
            $first = $future->first();
            // A different spelling is listed separately, never merged.
            $same = collect($this->earlierScans($report))->first(fn (array $earlier): bool => Str::lower(Str::ascii($earlier['keyword'])) === Str::lower(Str::ascii($first)));
            $note = 'This report measured and tracks “'.$scan['keyword'].'”. Recommended for later measurement, and not measured here: '.$future->map(fn (string $term): string => '“'.$term.'”')->implode(', ').'. One search was measured to keep this audit bounded; customers search in more than one way.'
                .($same !== null
                    ? ' A similar wording, “'.$same['keyword'].'”, was measured separately on '.$same['measured_on'].' (found at '.$same['found'].' of '.$same['valid'].' points) and is not combined with the current result.'
                    : '');
        }

        $volume = fn (string $term): ?int => collect($rows)->first(fn (array $row): bool => mb_strtolower($row['keyword']) === mb_strtolower($term))['national_volume'] ?? null;
        $selection = null;

        foreach (array_values($measured) as $scan) {
            $higher = collect($rows)->where('group', 'Customer search')->filter(fn (array $row): bool => ($row['national_volume'] ?? 0) > ($volume($scan['keyword']) ?? 0) && ! isset($measured[mb_strtolower($row['keyword'])]))->sortByDesc('national_volume')->first();

            $row = collect($rows)->first(fn (array $row): bool => mb_strtolower($row['keyword']) === mb_strtolower($scan['keyword']));

            if ($higher !== null && ($row['local_volume'] ?? null) !== null) {
                $selection = 'I measured “'.$scan['keyword'].'” because it is a city-wide search for your category with demand measured in your own city (about '.number_format($row['local_volume']).' a month). “'.$higher['keyword'].'” has a larger national figure ('.number_format($higher['national_volume']).' a month) but no figure for your city. Similar wordings overlap, so their volumes are not added together.';
            } elseif ($higher !== null) {
                $selection = '“'.$higher['keyword'].'” shows higher national demand ('.number_format($higher['national_volume']).' a month) than the measured “'.$scan['keyword'].'”'
                    .($volume($scan['keyword']) !== null ? ' ('.number_format($volume($scan['keyword'])).')' : '')
                    .'. The measured wording stays on this report because it is what was actually scanned. Similar wordings overlap, so their volumes are not added together.';
            }
        }

        $first = collect($rows)->first(fn (array $row): bool => $row['measured'] !== null);
        $local = collect($rows)->where('group', 'Customer search')->first(fn (array $row): bool => $row['scope'] === $scopes['neighbourhood']);

        if ($selection === null && $first !== null) {
            $selection = 'I measured “'.$first['keyword'].'”: it names the category and, among these searches, is the broadest way customers in your market look for it'
                .($first['national_volume'] !== null ? ' (about '.number_format($first['national_volume']).' searches a month across the country)' : '').'.';
        }

        if ($local !== null && $local['measured'] === null) {
            $selection = trim($selection.' “'.$local['keyword'].'” is the neighbourhood version. '
                .($local['local_volume'] === null && $local['national_volume'] === null
                    ? 'No demand estimate exists for it, which does not mean nobody searches it; I keep it as a search to watch.'
                    : 'It has its own demand estimate and remains a search to watch.'));
        }

        return [
            'selection_note' => $selection,
            'set_aside' => collect($rejected)->groupBy('group')->map(fn (Collection $items): array => $items->map(fn (array $row): string => $row['keyword'].' ('.$row['reason'].')')->all())->all(),
            'language_note' => $this->measurementLanguageNote($report),
            'rows' => $rows,
            'rejected' => $rejected,
            'scanned' => array_values($measured),
            'note' => $note,
        ];
    }

    /**
     * A scan made with another interface language than the market's is
     * disclosed rather than presented as a local-language baseline.
     */
    public function measurementLanguageNote(ProspectReport $report): ?string
    {
        $expected = $this->market($report)['code'] === 'RO' ? 'ro' : null;
        $used = collect((array) data_get($report->search_visibility, 'geographic', []))->pluck('language_code')->filter()->unique();

        if ($expected === null || $used->isEmpty() || $used->contains($expected)) {
            return null;
        }

        $name = fn (string $code): string => ['en' => 'English', 'ro' => 'Romanian'][$code] ?? strtoupper($code);

        return 'Measurement setting to know about: this map scan ran with Google’s '.$name((string) $used->first()).' interface language, not '.$name($expected).'. The search words were in '.$name($expected).', but treat the positions as indicative rather than as a correctly configured '.$name($expected).' baseline. The next audit uses '.$name($expected).'.';
    }

    /**
     * Editable, illustrative revenue assumptions for the business type. They
     * are not the business's real figures; the owner can change them.
     *
     * @return array{customer_value: float, customers: float, basis: string, basis_help: string}
     */
    public function calculatorProfile(ProspectReport $report): array
    {
        $ron = $this->market($report)['currency'] === 'RON';
        $category = mb_strtolower(Str::ascii((string) $report->category));
        // [USD value, RON value, customers per month, basis, help]
        $profile = match (true) {
            (bool) preg_match('/\b(bar|pub|club|lounge|cocktail)\b/', $category) => [25, 80, 20, 'Average spend per visit', 'One customer visit: drinks and food in a single visit.'],
            (bool) preg_match('/restaurant|cafe|coffee|bakery|pizzeria|bistro|diner|food/', $category) => [35, 90, 20, 'Average spend per visit', 'One customer visit: the typical bill per guest or table.'],
            (bool) preg_match('/dentist|dental|orthodont|clinic|doctor|medical|physician/', $category) => [1200, 1500, 3, 'Average revenue per new patient', 'The first-year value of one new patient.'],
            (bool) preg_match('/hotel|inn|hostel|motel|lodging|guest house|resort/', $category) => [250, 700, 4, 'Average booking value', 'One completed booking.'],
            (bool) preg_match('/salon|barber|spa|beauty|hair|nail|massage/', $category) => [70, 150, 10, 'Average appointment value', 'One completed appointment.'],
            (bool) preg_match('/plumb|hvac|heating|air conditioning|electric|roof|contractor|repair|cleaning|landscap|pest|locksmith|moving|painter/', $category) => [450, 1200, 4, 'Average completed job value', 'One completed job.'],
            (bool) preg_match('/store|shop|boutique|retail|gift|souvenir|market/', $category) => [50, 120, 15, 'Average purchase value', 'One customer purchase.'],
            default => [150, 400, 5, 'Average revenue per new customer', 'The typical revenue from one new customer. Change this to match your business.'],
        };

        return [
            'customer_value' => (float) ($ron ? $profile[1] : $profile[0]),
            'customers' => (float) $profile[2],
            'unit' => str_contains($profile[3], 'per visit') ? 'Additional customer visits per month' : 'Additional customers per month',
            'basis' => $profile[3],
            'basis_help' => $profile[4],
        ];
    }

    /**
     * Descriptive peer statistics from the displayed competitors only.
     *
     * @return array<string, mixed>|null
     */
    /**
     * Retained measurements of other searches, listed separately so they are
     * never combined with the current one or read as a ranking change.
     *
     * @return array<int, array{keyword: string, measured_on: string, found: int, top_three: int, valid: int}>
     */
    public function earlierScans(ProspectReport $report): array
    {
        return collect((array) data_get($report->search_visibility, 'historical_geographic', []))
            ->map(function (array $scan): array {
                $valid = collect((array) ($scan['points'] ?? []))->filter(fn (array $point): bool => ($point['status'] ?? null) !== 'provider_failure');
                $found = $valid->filter(fn (array $point): bool => is_numeric($point['position'] ?? null));

                return [
                    'keyword' => (string) ($scan['keyword'] ?? ''),
                    'measured_on' => Carbon::parse((string) ($scan['observed_at'] ?? now()))->format('M j, Y'),
                    'found' => $found->count(),
                    'top_three' => $found->filter(fn (array $point): bool => (int) $point['position'] <= 3)->count(),
                    'valid' => $valid->count(),
                ];
            })
            ->values()
            ->all();
    }

    /**
     * Every retained non-current measurement, kept separate so it is never
     * summed with the current value or read as a ranking change.
     *
     * @param  array{current: array<int, array<string, mixed>>, prior: array<int, array<string, mixed>>, historical: array<int, array<string, mixed>>}  $authoritative
     * @return array<int, array<string, mixed>>
     */
    public function measurementHistory(array $authoritative): array
    {
        $visibilityService = app(LocalVisibilityService::class);

        return collect([...$authoritative['prior'], ...$authoritative['historical']])
            ->map(function (array $scan) use ($visibilityService): array {
                $metrics = $visibilityService->computeForScans([$scan]);

                return [
                    'keyword' => (string) ($scan['keyword'] ?? ''),
                    'measured_on' => Carbon::parse((string) ($scan['observed_at'] ?? now()))->format('M j, Y'),
                    'grid_size' => $visibilityService->gridSize($scan),
                    'valid' => (int) ($metrics['valid_observations'] ?? 0),
                    'found' => (int) ($metrics['found_observations'] ?? 0),
                    'top_three' => (int) ($metrics['top_three_observations'] ?? 0),
                    'top_ten' => (int) ($metrics['top_ten_observations'] ?? 0),
                    'average_observed_rank' => $metrics['average_observed_rank'] ?? null,
                    'configuration_fingerprint' => (string) data_get($scan, 'configuration.fingerprint', ''),
                ];
            })
            ->values()
            ->all();
    }

    /**
     * @param  array{current: array<int, array<string, mixed>>, prior: array<int, array<string, mixed>>, historical: array<int, array<string, mixed>>}  $authoritative
     * @return array<int, array<string, mixed>>
     */
    public function measurementComparison(array $authoritative): array
    {
        $comparator = app(RankingComparisonService::class);
        $priorByKeyword = collect($authoritative['prior'])->keyBy(fn (array $scan): string => mb_strtolower(trim((string) ($scan['keyword'] ?? '')), 'UTF-8'));

        return collect($authoritative['current'])
            ->map(function (array $scan) use ($comparator, $priorByKeyword): ?array {
                $keyword = mb_strtolower(trim((string) ($scan['keyword'] ?? '')), 'UTF-8');
                $prior = $priorByKeyword->get($keyword);

                if (! is_array($prior)) {
                    return null;
                }

                $comparison = $comparator->compare($prior, $scan);
                $comparison['keyword'] = (string) ($scan['keyword'] ?? '');

                return $comparison;
            })
            ->filter()
            ->values()
            ->all();
    }

    /**
     * @param  array<int, array<string, mixed>>  $current
     */
    private function measurementFingerprint(array $current): string
    {
        $rows = collect($current)
            ->map(fn (array $scan): string => implode('|', [
                mb_strtolower(trim((string) ($scan['keyword'] ?? '')), 'UTF-8'),
                (string) app(LocalVisibilityService::class)->gridSize($scan),
                (string) ($scan['observed_at'] ?? ''),
                (string) data_get($scan, 'configuration.fingerprint', ''),
            ]))
            ->sort()
            ->values()
            ->all();

        return hash('sha256', implode("\n", $rows));
    }

    /**
     * Honest statement of what the competitor figures are measured over.
     */
    private function competitorScope(ProspectReport $report, int $competitorCount): string
    {
        $scans = app(LocalVisibilityService::class)->headlineScans($report);
        $cells = $this->validCellCount(collect($scans));
        $enriched = collect((array) ($report->competitor_intelligence['direct'] ?? []))
            ->concat((array) ($report->competitor_intelligence['service_specific'] ?? []))
            ->filter(fn (array $competitor): bool => ($competitor['profile_status'] ?? null) === 'observed')
            ->count();

        return 'Comparisons use the '.$competitorCount.' competitors shown above. Share figures are calculated over '.number_format($cells)
            .' valid sampled query-location observations from the current '.count($scans).' map scan'.(count($scans) === 1 ? '' : 's').'; each observation is one search from one grid point, not a unique physical location. Public profile fields (category, description, website, phone, hours and photo count) were collected for '.$enriched.' competitor'.($enriched === 1 ? '' : 's').' that had a stable Google identifier. Individual photo files and Google posts were not collected for this report.';
    }

    public function competitorStats(ProspectReport $report): ?array
    {
        $intelligence = (array) ($report->competitor_intelligence ?? []);
        $competitors = collect([
            ...(array) ($intelligence['direct'] ?? []),
            ...(array) ($intelligence['service_specific'] ?? []),
        ])->values()->all();

        $ratings = collect($competitors)->pluck('rating')->filter(fn ($v): bool => is_numeric($v))->map(fn ($v): float => (float) $v)->values();
        $counts = collect($competitors)->pluck('review_count')->filter(fn ($v): bool => is_numeric($v))->map(fn ($v): int => (int) $v)->values();

        if ($ratings->isEmpty() && $counts->isEmpty()) {
            return null;
        }

        $median = function ($values): float|int|null {
            $sorted = $values->sort()->values();
            $n = $sorted->count();

            if ($n === 0) {
                return null;
            }

            return $n % 2 === 1 ? $sorted[intdiv($n, 2)] : ($sorted[$n / 2 - 1] + $sorted[$n / 2]) / 2;
        };
        $ownRating = data_get($report->business_snapshot, 'rating');
        $ownReviews = data_get($report->business_snapshot, 'review_count');
        $medianRating = $median($ratings);
        $medianReviews = $median($counts);
        $notes = [];

        if (is_numeric($ownRating) && $medianRating !== null) {
            $diff = round((float) $ownRating - (float) $medianRating, 1);
            $notes[] = 'Your rating is '.number_format((float) $ownRating, 1).' compared with a median of '.number_format((float) $medianRating, 1).($diff < 0 ? ' ('.number_format(abs($diff), 1).' lower).' : ($diff > 0 ? ' ('.number_format($diff, 1).' higher).' : ' (the same).'));
        }

        if (is_numeric($ownReviews) && $medianReviews !== null) {
            $notes[] = 'You have '.number_format((int) $ownReviews).' reviews compared with a median of '.number_format((int) $medianReviews).'.';
        }

        $ownCategory = mb_strtolower(trim((string) $report->category));
        $sameCategory = collect($competitors)->filter(fn ($c): bool => mb_strtolower(trim((string) ($c['category'] ?? ''))) === $ownCategory && $ownCategory !== '')->count();

        if ($competitors !== [] && $ownCategory !== '') {
            $notes[] = $sameCategory.' of the '.count($competitors).' compared businesses use the same primary category as you ('.$report->category.').';
        }

        $leaders = collect($this->areaLeaders($report, 20));

        foreach (['top_three_share' => 'the top three', 'top_ten_share' => 'the top ten'] as $metric => $place) {
            $best = (int) $leaders->max($metric);

            if ($best > 0) {
                $names = $leaders->where($metric, $best)->pluck('name')->values()->all();
                $notes[] = $this->joinNatural($names).(count($names) === 1 ? ' leads' : ' are tied for').' '.$place.', appearing there in '.$best.'% of valid sampled observations.';
            }
        }

        $notes[] = 'These are descriptive comparisons with the businesses shown above. I do not claim that ratings, review counts, photos or posts cause the ranking differences.';

        return [
            'count' => count($competitors),
            'scope' => $this->competitorScope($report, count($competitors)),
            'median_rating' => $medianRating === null ? null : round((float) $medianRating, 1),
            'median_review_count' => $medianReviews === null ? null : (int) round((float) $medianReviews),
            'notes' => $notes,
        ];
    }

    /**
     * @return array{rating: string|null, review_count: string|null, review_growth_plan: array<int, string>}
     */
    public function reputation(ProspectReport $report): array
    {
        $rating = data_get($report->business_snapshot, 'rating');
        $reviewCount = data_get($report->business_snapshot, 'review_count');
        $steps = data_get($this->sanitizedPreparedWork((array) $report->prepared_work), 'review_growth_plan.steps', []);

        $distribution = collect((array) data_get($report->business_snapshot, 'rating_distribution', []))
            ->mapWithKeys(fn ($count, $stars): array => [(int) $stars => max(0, (int) $count)])
            ->only([1, 2, 3, 4, 5]);
        $distributionTotal = $distribution->sum();
        $rows = $distributionTotal > 0
            ? collect([5, 4, 3, 2, 1])->map(fn (int $stars): array => [
                'stars' => $stars,
                'count' => (int) ($distribution[$stars] ?? 0),
                'percent' => (int) round(100 * ((int) ($distribution[$stars] ?? 0)) / $distributionTotal),
            ])->all()
            : [];
        $positive = (int) ($distribution[4] ?? 0) + (int) ($distribution[5] ?? 0);
        $negative = (int) ($distribution[1] ?? 0) + (int) ($distribution[2] ?? 0);
        $growthSteps = array_values(array_filter((array) $steps, fn ($step): bool => filled((string) $step)));

        if ($growthSteps === []) {
            $growthSteps = [
                'Invite every eligible customer to share an honest review after their visit, regardless of how it went.',
                'Use a simple QR code or short link to your Google review page, with no incentives and no suggested wording.',
                'Reply to every review, positive or critical, in a calm and specific tone.',
            ];
        }

        return [
            'rating' => is_numeric($rating) ? number_format((float) $rating, 1) : null,
            'review_count' => is_numeric($reviewCount) ? number_format((int) $reviewCount) : null,
            'distribution' => $rows,
            'distribution_total' => $distributionTotal,
            'positive_percent' => $distributionTotal > 0 ? (int) round(100 * $positive / $distributionTotal) : null,
            'critical_percent' => $distributionTotal > 0 ? (int) round(100 * $negative / $distributionTotal) : null,
            'review_growth_plan' => $growthSteps,
        ];
    }

    /**
     * Semantically distinct tracking keywords chosen for geographic monitoring.
     *
     * @return array<int, array<string, mixed>>
     */
    public function trackingKeywords(ProspectReport $report): array
    {
        $candidates = collect(data_get($report->search_demand, 'geo_tracking_candidates', []));

        if ($candidates->isEmpty()) {
            $candidates = collect(data_get($report->search_intelligence, 'geo_tracking_candidates', []));
        }

        $measured = collect((array) data_get($report->search_visibility, 'geographic', []))
            ->map(fn (mixed $scan): string => mb_strtolower((string) data_get($scan, 'keyword')))
            ->all();

        return $candidates
            ->filter(fn ($candidate): bool => filled($candidate['keyword'] ?? null))
            ->take(3)
            ->map(fn (array $candidate): array => [
                'keyword' => (string) $candidate['keyword'],
                // A selected acquisition term is category discovery, whatever
                // the provider's generic intent label says.
                'status' => in_array(mb_strtolower((string) $candidate['keyword']), $measured, true) ? 'Measured on Google Maps' : 'Selected, not measured yet',
                'intent' => $this->presentedIntent($candidate, $report, 'acquisition_keywords'),
                'why' => $this->customerNeed((string) $candidate['keyword'], $report, $candidate),
            ])
            ->values()
            ->all();
    }

    /**
     * Deterministic first-pass ranking narrative. It states only measured
     * facts and leaves causal claims out. The Admin AI Brain module can refine
     * these into specific investigations when generation is available.
     *
     * @param  array<int, array<string, mixed>>  $perKeyword
     * @param  array<string, mixed>  $offeringVisibility
     * @return array<string, mixed>
     */
    public function rankingNarrative(array $perKeyword, array $offeringVisibility): array
    {
        $measured = collect($perKeyword)->filter(fn (array $row): bool => ($row['valid_points'] ?? 0) > 0)->values();
        $strong = $measured->filter(fn (array $row): bool => ($row['top_three_share'] ?? 0) >= 50 && ($row['found_share'] ?? 0) >= 60);
        $weak = $measured->filter(fn (array $row): bool => ($row['found_share'] ?? 0) < 50);

        $summary = $measured->isEmpty()
            ? 'No sampled geographic ranking measurements are available yet.'
            : ($weak->count() > 0
                ? 'Sampled Maps visibility is uneven: '.$weak->count().' measured search'.($weak->count() === 1 ? '' : 'es').' found this business in fewer than half of sampled points.'
                : ($strong->count() > 0
                    ? 'Sampled Maps visibility is strongest for '.$strong->pluck('keyword')->implode(', ').'.'
                    : 'Sampled Maps visibility is present but not consistently in the top three.'));

        $investigations = $weak
            ->take(3)
            ->map(fn (array $row): array => [
                'keyword' => $row['keyword'],
                'question' => 'Why does this business not appear in more sampled points for “'.$row['keyword'].'”?',
            ])
            ->values()
            ->all();

        $offeringRows = collect($offeringVisibility['offerings'] ?? []);
        $opportunities = $offeringRows
            ->filter(fn (array $row): bool => in_array($row['status'] ?? null, ['weak', 'potential'], true))
            ->take(3)
            ->map(fn (array $row): array => [
                'offering' => $row['offering'],
                'reason' => $row['status'] === 'weak'
                    ? 'This offering is measured in sampled searches but rarely found.'
                    : 'This offering appears but could improve its top-three presence.',
            ])
            ->values()
            ->all();

        return compact('summary', 'investigations', 'opportunities');
    }

    /**
     * Premium customer-search summary: the meaningful searches that matter
     * first, with the exhaustive research inventory kept in supporting
     * details. Candidate offerings stay clearly unverified.
     *
     * @return array{acquisition: array<int, array<string, mixed>>, candidate_services: array<int, array<string, mixed>>}
     */
    public function keywordHighlights(ProspectReport $report): array
    {
        $format = function (array $row, bool $candidate) use ($report): array {
            $keyword = (string) ($row['keyword'] ?? '');
            $local = is_numeric($row['search_volume_local'] ?? null) ? (int) $row['search_volume_local'] : null;
            $national = is_numeric($row['search_volume_national'] ?? null) ? (int) $row['search_volume_national'] : null;

            return [
                'keyword' => $keyword,
                'meaning' => $this->customerNeed($keyword, $report, $row, $candidate),
                'intent' => $this->presentedIntent($row, $report, $candidate ? 'candidate_services' : 'acquisition_keywords'),
                'local_volume' => $local,
                'national_volume' => $national,
                'requires_confirmation' => $candidate || (bool) ($row['requires_confirmation'] ?? false),
            ];
        };

        $acquisition = collect(data_get($report->search_demand, 'acquisition_keywords', data_get($report->search_demand, 'keywords', [])))
            ->take(6)
            ->map(fn (array $row): array => $format($row, false))
            ->values()
            ->all();
        $candidates = collect(data_get($report->search_demand, 'candidate_services', []))
            ->take(3)
            ->map(fn (array $row): array => $format($row, true))
            ->values()
            ->all();

        return [
            'acquisition' => $acquisition,
            'candidate_services' => $candidates,
        ];
    }

    /**
     * What the person typing this search wants. The AI classifier's
     * per-keyword explanation is used whenever one exists, so two searches in
     * the same geographic scope do not collapse into the same generic sentence.
     * The deterministic location reading remains the fallback.
     *
     * @param  array<string, mixed>|null  $row
     */
    private function customerNeed(string $keyword, ProspectReport $report, ?array $row = null, bool $toConfirm = false): string
    {
        $taxonomy = app(QueryTaxonomy::class);
        $business = (array) $report->business_snapshot;
        $address = (string) $report->address;
        $city = $taxonomy->city($address);
        $category = mb_strtolower(trim((string) $report->category)) ?: 'business like yours';
        $one = (preg_match('/^[aeiou]/', $category) === 1 ? 'an ' : 'a ').$category;
        $explained = $this->preferredWhyItMatters($row, $keyword, $report);

        if ($toConfirm) {
            $base = $explained ?? 'Someone looking for something more specific than '.$one.'.';

            return rtrim($base, '. ').'. I only use this if you confirm that you offer it.';
        }

        if ($explained !== null) {
            return $explained;
        }

        $area = preg_match('/(?:Bulevardul|Bd\.?|Strada|Str\.?|Calea|Șoseaua|Soseaua|Aleea)\s+([^,\d]+)/iu', $address, $matches) === 1 ? trim($matches[1]) : null;

        return match ($taxonomy->scope($keyword, $business, $city)) {
            'neighbourhood' => 'Someone who wants '.$one.' in '.($area === null ? 'your part of town' : 'the '.$area.' area').' specifically, not just anywhere in the city.',
            'city' => 'Someone choosing '.$one.' anywhere in '.($city ?: 'the city').' and comparing the options.',
            QueryTaxonomy::PROXIMITY => 'Someone who wants '.$one.' close to where they are right now.',
            default => 'Someone looking for '.$one.' without naming a place; Google decides which are close enough.',
        };
    }

    /**
     * @param  array<string, mixed>|null  $row
     */
    private function preferredWhyItMatters(?array $row, string $keyword = '', ?ProspectReport $report = null): ?string
    {
        $text = trim((string) ($row['why_it_matters'] ?? ''));

        if ($text === '' || mb_strlen($text) > 320 || preg_match('/\{\{|why_it_matters\s*:/i', $text) === 1) {
            return null;
        }

        return $report === null ? $text : ($this->englishExplanation($text, $keyword, $report) ?? $text);
    }

    /**
     * The customer-facing intent is derived from what the search adds to the
     * verified business, not from a provider's generic navigational or
     * informational label. Unbranded local discovery is local discovery.
     *
     * @param  array<string, mixed>  $row
     */
    private function presentedIntent(array $row, ProspectReport $report, string $group): ?string
    {
        if ($group === 'own_brand_keywords') {
            return 'Branded search';
        }

        if ($group === 'informational_topics') {
            return 'Information search';
        }

        if ($group === 'candidate_services') {
            return 'Unverified opportunity';
        }

        $keyword = (string) ($row['keyword'] ?? '');
        $business = (array) $report->business_snapshot;
        $locality = app(QueryTaxonomy::class)->city((string) $report->address);

        if (app(QueryTaxonomy::class)->type($keyword, $business, $locality) === QueryTaxonomy::OFFERING) {
            return 'Service search';
        }

        return match (app(QueryTaxonomy::class)->scope($keyword, $business, $locality)) {
            QueryTaxonomy::PROXIMITY => 'Near-me search',
            'neighbourhood' => 'Neighbourhood search',
            'city' => 'Local discovery',
            default => 'Local discovery',
        };
    }

    private function englishIntent(string $intent): ?string
    {
        $intent = mb_strtolower(trim($intent));
        $labels = [
            'discovery' => 'Discovery', 'descoperire' => 'Discovery', 'comparison' => 'Comparison', 'comparare' => 'Comparison',
            'transactional' => 'Ready to choose', 'tranzac' => 'Ready to choose', 'navigational' => 'Looking for a specific business',
            'informational' => 'Looking for information', 'informa' => 'Looking for information', 'local' => 'Local search',
        ];
        $found = [];

        foreach ($labels as $needle => $label) {
            if (str_contains($intent, $needle) && ! in_array($label, $found, true)) {
                $found[] = $label;
            }
        }

        return $found === [] ? ($intent === '' ? null : 'Customer search') : implode(' / ', $found);
    }

    private function englishExplanation(string $text, string $keyword, ProspectReport $report): ?string
    {
        $text = trim($text);

        if ($text !== '' && preg_match('/[ăâîșțĂÂÎȘȚ]|\b(utilizatorul|caută|pentru|baruri|lista|oraș)\b/u', $text) !== 1) {
            return $text;
        }

        $category = trim((string) $report->category);

        return $category === ''
            ? "A local search customers use to find businesses like yours: \"{$keyword}\"."
            : "A local search customers use to find a {$category} near them: \"{$keyword}\".";
    }

    /**
     * @return array<string, mixed>
     */
    public function identityVerification(ProspectReport $report): array
    {
        $method = (string) ($report->identity_verification ?? data_get($report->business_snapshot, 'identity_verification', ''));
        $location = (array) data_get($report->business_snapshot, 'location', []);
        $latitude = data_get($location, 'latitude', data_get($location, 'lat'));
        $longitude = data_get($location, 'longitude', data_get($location, 'lng'));

        return [
            'business_name' => trim((string) $report->business_name),
            'place_id' => $report->place_id ? (string) $report->place_id : null,
            'cid' => $report->cid ? (string) $report->cid : null,
            'address' => trim((string) $report->address),
            'method' => $method !== '' ? $method : 'not_verified',
            'method_label' => match ($method) {
                'place_id_exact' => 'Exact Google place ID match',
                'cid_exact' => 'Exact Google client ID match',
                'name_address_corroborated' => 'Name and address corroborated',
                'authorized_google' => 'Authorized Google Business Profile',
                'authorized_google_plus_public_match' => 'Authorized Google profile confirmed against the public listing',
                default => 'Identity could not be confirmed',
            },
            'latitude' => is_numeric($latitude) ? (float) $latitude : null,
            'longitude' => is_numeric($longitude) ? (float) $longitude : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    /**
     * Minimal owner questions derived from the same findings that drive the
     * growth plan: missing facts first (they unlock prepared work), then the
     * confirmations the AI preparation step asked for. Known facts are never
     * asked again.
     *
     * @return array<int, array{topic: string, question: string, unlocks: string}>
     */
    public function ownerQuestions(ProspectReport $report): array
    {
        $connected = $report->audit_mode === 'connected';
        $snapshot = (array) ($connected ? $report->profile_snapshot : $report->business_snapshot);
        $questions = [];

        if ($connected ? blank($snapshot['regular_hours'] ?? null) : blank($this->openingHours($snapshot))) {
            $questions[] = ['topic' => 'Opening hours', 'question' => 'What are your opening hours for each day, including any days you are closed?', 'unlocks' => 'I can prepare the exact hours change for you to approve and publish on Google.'];
        }

        if (blank($snapshot['primary_phone'] ?? $snapshot['phone'] ?? null)) {
            $questions[] = ['topic' => 'Phone number', 'question' => 'Which phone number should customers use to call you?', 'unlocks' => 'I can prepare the phone change for you to approve and publish on Google.'];
        }

        if (blank($snapshot['website'] ?? null)) {
            $questions[] = ['topic' => 'Website or social page', 'question' => 'Is there a website, booking page or social media page customers should use?', 'unlocks' => 'I can prepare the link change for your approval and use the page to check facts.'];
        }

        if ($this->knownOfferings($report) === []) {
            $questions[] = ['topic' => 'What you offer', 'question' => $this->offeringQuestion($report), 'unlocks' => 'I can write an accurate description and service list instead of guessing.'];
        }

        $bucket = function (string $text): ?string {
            $lower = mb_strtolower($text);

            return match (true) {
                (bool) preg_match('/hours|schedule|orar|program/u', $lower) => 'hours',
                (bool) preg_match('/phone|telefon|call/u', $lower) => 'phone',
                (bool) preg_match('/website|site\b|social|online|facebook|instagram|link|pagin/u', $lower) => 'web',
                (bool) preg_match('/service|offer|product|menu|ofert|servic|treatment|what you sell|sell/u', $lower) => 'offer',
                (bool) preg_match('/descri/u', $lower) => 'offer',
                default => null,
            };
        };
        $covered = collect($questions)->map(fn (array $q): ?string => $bucket($q['topic'].' '.$q['question']))->filter()->all();
        $offerIndex = array_search('What you offer', array_column($questions, 'topic'), true);
        $known = [
            'hours' => $connected ? filled($snapshot['regular_hours'] ?? null) : filled($this->openingHours($snapshot)),
            'phone' => filled($snapshot['primary_phone'] ?? $snapshot['phone'] ?? null),
            'web' => filled($snapshot['website'] ?? null),
        ];

        foreach ((array) data_get($report->prepared_work, 'confirmation_requests', []) as $request) {
            $topic = trim((string) ($request['topic'] ?? ''));
            $question = trim((string) ($request['question'] ?? ''));

            $question = preg_replace('/\bYour profile shows\b/i', 'Your listing and customer feedback mention', $question) ?? $question;

            if ($topic === '' || $question === '' || ReviewPolicyGuard::violates($question)) {
                continue;
            }

            $kind = preg_match('/different|choose you|stand out|sets you apart/iu', $topic.' '.$question) === 1 ? 'difference' : $bucket($topic.' '.$question);

            if ($kind === 'difference' && $offerIndex !== false) {
                $questions[$offerIndex]['question'] = rtrim($questions[$offerIndex]['question'], ' .!?').'. What is one genuine reason they choose you?';

                continue;
            }

            $repeatsKnownBasic = match ($kind) {
                'hours' => $known['hours'],
                'phone' => $known['phone'] && preg_match('/phone number should customers use|which phone number/iu', $question) === 1,
                'web' => $known['web'] && preg_match('/website, booking page or social media page|which website/iu', $question) === 1,
                default => false,
            };

            if ($repeatsKnownBasic) {
                continue;
            }

            if ($kind !== null && in_array($kind, $covered, true)) {
                continue;
            }

            if ($kind !== null) {
                $covered[] = $kind;
            }

            $questions[] = ['topic' => $topic, 'question' => $question, 'unlocks' => 'I can prepare the related improvement for your approval.'];
        }

        return array_slice($questions, 0, 6);
    }

    /**
     * Offerings Greplio can already see from structured profile data or the
     * shared business-understanding contract. Website-only claims are treated
     * as observed evidence, not confirmed facts.
     *
     * @return array<int, string>
     */
    private function knownOfferings(ProspectReport $report): array
    {
        $connected = $report->audit_mode === 'connected';
        $snapshot = (array) ($connected ? $report->profile_snapshot : $report->business_snapshot);
        $items = collect();

        foreach (array_filter((array) ($snapshot['services'] ?? $snapshot['service_items'] ?? [])) as $service) {
            if (is_string($service)) {
                $items->push($service);
            } elseif (is_array($service)) {
                $items->push($service['name'] ?? $service['title'] ?? $service['service'] ?? null);
            }
        }

        $dimension = data_get($report->business_understanding, 'dimensions.services_products', []);

        if (is_array($dimension)
            && in_array($dimension['status'] ?? null, ['confirmed_fact', 'observed_evidence'], true)
            && is_array($dimension['value'] ?? null)) {
            $items->push(...array_map(fn (mixed $item): string => trim((string) $item), $dimension['value']));
        }

        return $items
            ->map(fn (mixed $item): string => trim((string) $item))
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    private function offeringQuestion(ProspectReport $report): string
    {
        $name = trim((string) $report->business_name);
        $subject = $name !== '' ? $name : 'this business';
        $category = mb_strtolower(trim((string) $report->category));
        $context = $category !== '' ? ' as '.(preg_match('/^[aeiou]/', $category) === 1 ? 'an ' : 'a ').$category : '';

        return 'What do customers actually come to '.$subject.$context.' for, and which of those offerings should Google list first?';
    }

    public function profileFindings(ProspectReport $report): array
    {
        $snapshot = (array) $report->business_snapshot;
        $available = $this->groupedAttributes((array) data_get($snapshot, 'available_attributes', []));
        $unavailable = (array) data_get($snapshot, 'unavailable_attributes', []);

        return [
            'primary_category' => filled($snapshot['category'] ?? null) ? (string) $snapshot['category'] : null,
            'additional_categories' => array_values(array_filter(
                array_map('strval', (array) ($snapshot['additional_categories'] ?? [])),
            )),
            'services' => $this->serviceRows((array) ($snapshot['services'] ?? [])),
            'service_inventory' => $this->serviceInventory($report),
            'profile_field_matrix' => (array) $report->profile_field_matrix,
            'attributes' => $available,
            'accessibility' => $this->accessibility($available, $unavailable),
            'total_photos' => is_numeric($snapshot['total_photos'] ?? null) ? (int) $snapshot['total_photos'] : null,
            'is_claimed' => $snapshot['is_claimed'] ?? null,
            'checklist' => $checklist = $this->profileChecklist($snapshot, $report->audit_mode === 'connected'),
            'checklist_legend' => app(ProfileChecklist::class)->legend($checklist),
        ];
    }

    /**
     * Customer-facing service inventory derived from the reusable audit
     * inventory. Confirmed offerings and candidate offerings stay separate so
     * presentation never promotes a keyword or website mention into a fact.
     *
     * @return array<string, mixed>
     */
    private function serviceInventory(ProspectReport $report): array
    {
        $inventory = (array) $report->service_inventory;
        $services = collect((array) ($inventory['services'] ?? []));

        return [
            'primary_category' => $inventory['primary_category'] ?? $report->category,
            'confirmed' => $services
                ->whereIn('status', ['not_evaluated', 'existing_appropriate', 'missing'])
                ->map(fn (array $service): array => [
                    'name' => $service['name'],
                    'description' => $service['description'] ?? null,
                    'proposed_description' => $service['proposed_description'] ?? null,
                    'status' => $service['status'],
                ])
                ->values()
                ->all(),
            'candidates' => $services
                ->whereIn('status', ['possible_confirmation', 'market_opportunity', 'needs_improvement'])
                ->map(fn (array $service): array => [
                    'name' => $service['name'],
                    'description' => $service['description'] ?? null,
                    'proposed_description' => $service['proposed_description'] ?? null,
                    'status' => $service['status'],
                ])
                ->values()
                ->all(),
            'existing_preserved' => array_values((array) ($inventory['existing_preserved'] ?? [])),
        ];
    }

    /**
     * @param  array<string, mixed>  $snapshot
     * @return array<int, array{field: string, state: string, label: string, value: string|null, owner_action: string|null}>
     */
    private function profileChecklist(array $snapshot, bool $connected): array
    {
        $grouped = $this->groupedAttributes((array) ($snapshot['available_attributes'] ?? []));
        $accessibility = $this->accessibility($grouped, (array) ($snapshot['unavailable_attributes'] ?? []));
        $accessibility['unavailable'] = array_map(fn (string $key): string => $this->humanAttribute($key), $accessibility['unavailable']);

        return app(ProfileChecklist::class)->rows($snapshot, [
            'opening_hours' => $this->openingHours($snapshot),
            'services' => array_column($this->serviceRows((array) ($snapshot['services'] ?? [])), 'name'),
            'accessibility' => $accessibility,
            'attributes' => implode('; ', array_map(fn (array $group): string => $group['group'].': '.implode(', ', $group['values']), $grouped)),
        ], $connected);
    }

    private function humanAttribute(string $key): string
    {
        $key = preg_replace('/^(has|is|offers|accepts|requires|serves)_/i', '', $key) ?? $key;

        return ucfirst(trim(str_replace('_', ' ', $key)));
    }

    /**
     * @return array<string, mixed>
     */
    public function reviewsActivity(ProspectReport $report): array
    {
        $activity = (array) data_get($report->business_snapshot, 'reviews_activity', []);
        // Historical wrapper artefact: an entry with neither text nor date is not a review.
        $recent = array_values(array_filter((array) ($activity['recent'] ?? []), fn ($row): bool => is_array($row) && (filled($row['text'] ?? null) || filled($row['date'] ?? null))));

        if (count($recent) !== count((array) ($activity['recent'] ?? []))) {
            $activity['recent'] = $recent;
            $activity['sampled_count'] = count($recent);
            $activity['observed'] = $recent !== [];
            $activity['unanswered_count'] = 0;
            $activity['latest_review_age_days'] = null;
            $activity['reply_rate_percent'] = null;
        }

        return [
            'observed' => (bool) ($activity['observed'] ?? false),
            'sampled_count' => (int) ($activity['sampled_count'] ?? 0),
            'latest_review_age_days' => $activity['latest_review_age_days'] ?? null,
            'reviews_last_90_days' => (int) ($activity['reviews_last_90_days'] ?? 0),
            'observed_owner_replies' => (int) ($activity['observed_owner_replies'] ?? 0),
            'reply_rate_percent' => $activity['reply_rate_percent'] ?? null,
            'average_reply_delay_days' => $activity['average_reply_delay_days'] ?? null,
            'unanswered_count' => (int) ($activity['unanswered_count'] ?? 0),
            'recent' => array_slice(array_values(array_filter((array) ($activity['recent'] ?? []), fn (array $row): bool => filled($row['text'] ?? null))), 0, 3),
            'limitations' => (array) ($activity['limitations'] ?? []),
            'explanation' => $this->reviewEvidenceExplanation($report, (bool) ($activity['observed'] ?? false)),
            'insights' => $this->reviewInsights($report, $activity),
        ];
    }

    /**
     * @param  array<string, mixed>  $activity
     * @return array<string, mixed>|null
     */
    private function reviewInsights(ProspectReport $report, array $activity): ?array
    {
        $themes = (array) ($activity['themes'] ?? []);

        if (($themes['status'] ?? null) !== 'available') {
            return null;
        }

        $themes = app(ReviewThemeService::class)->judge($themes, $report->observed_at ?? now());
        $retrieved = (int) ($activity['sampled_count'] ?? 0);
        $rows = collect((array) ($themes['themes'] ?? []))->map(fn (array $theme): array => [
            ...$theme,
            'last_mentioned' => filled($theme['latest_date'] ?? null) ? Carbon::parse($theme['latest_date'])->format('M Y') : null,
        ]);
        $total = (int) (data_get($activity, 'retrieval.listing_reviews_count') ?: data_get($report->business_snapshot, 'review_count', 0));
        $replied = (int) ($activity['observed_owner_replies'] ?? 0);

        return [
            'positive' => $rows->where('sentiment', 'positive')->values()->all(),
            'complaints' => $rows->where('sentiment', 'complaint')->values()->all(),
            'recommendations' => (array) ($themes['recommendations'] ?? []),
            'reply_drafts' => $this->replyDrafts($report, (array) data_get($activity, 'reply_drafts.items', [])),
            'coverage' => $this->reviewCoverage($report, $activity, $total),
            'basis' => 'I retrieved '.$retrieved.' of '.$total.' Google reviews; '.(int) ($themes['reviews_with_text'] ?? 0).' of them include written text, and the themes come only from those. Several are years old, so check each date before acting.',
            'recent' => (int) ($activity['reviews_last_90_days'] ?? 0).' of the retrieved reviews arrived in the last 90 days.',
            'replies' => $replied === 0
                ? 'None of the '.$retrieved.' retrieved reviews has an owner reply.'
                : $replied.' of the '.$retrieved.' retrieved reviews have an owner reply.',
        ];
    }

    /**
     * An unsafe draft for a critical review is replaced by a neutral reply; an
     * unsafe draft for praise is simply left out.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @return array<int, array<string, mixed>>
     */
    private function replyDrafts(ProspectReport $report, array $items): array
    {
        $service = app(ReviewReplyDraftService::class);
        $language = $this->market($report)['code'] === 'RO' ? 'ro' : 'en';

        return collect($items)
            ->map(function (array $draft) use ($report, $service, $language): ?array {
                $draft['neutral'] = false;

                if (! $service->isSafe(($draft['reply'] ?? '').' '.($draft['reply_english'] ?? ''))) {
                    if (($draft['rating'] ?? 5) > 3) {
                        return null;
                    }

                    $draft = [...$draft, ...$service->neutralReply($language), 'neutral' => true];
                }

                // Earlier drafts stored a cut excerpt; the retained review is complete.
                $stored = rtrim((string) ($draft['review_excerpt'] ?? ''), '…');
                $full = collect((array) data_get($report->business_snapshot, 'reviews_activity.sample', []))
                    ->first(fn (mixed $row): bool => $stored !== '' && ($row['date'] ?? null) === ($draft['date'] ?? null)
                        && str_starts_with((string) preg_replace('/\s+/u', ' ', trim((string) ($row['text'] ?? ''))), (string) preg_replace('/\s+/u', ' ', $stored)));
                $excerpt = $full === null ? (string) ($draft['review_excerpt'] ?? '') : ReviewReplyDraftService::excerpt((string) $full['text']);

                return [...$draft, 'review_excerpt' => $excerpt, 'shortened' => str_ends_with($excerpt, '…'),
                    'written_on' => filled($draft['date'] ?? null) ? Carbon::parse($draft['date'])->format('M Y') : null];
            })
            ->filter()
            ->values()
            ->all();
    }

    /**
     * @param  array<string, mixed>  $activity
     * @return array<int, array{label: string, value: int}>
     */
    private function reviewCoverage(ProspectReport $report, array $activity, int $total): array
    {
        $sample = collect((array) ($activity['sample'] ?? []));
        $retrieved = (int) ($activity['sampled_count'] ?? 0);
        $written = (int) data_get($activity, 'themes.reviews_with_text', $sample->filter(fn (mixed $row): bool => filled(data_get($row, 'text')))->count());
        $rows = [
            ['label' => 'Ratings Google reports', 'value' => $total],
            ['label' => 'Individual reviews retrieved', 'value' => $retrieved],
            ['label' => 'With written text', 'value' => $written],
            ['label' => 'Rating only, no text', 'value' => max(0, $retrieved - $written)],
        ];

        if ($sample->isNotEmpty() && $sample->count() === $retrieved) {
            $rows[] = ['label' => 'With a date', 'value' => $sample->filter(fn (mixed $row): bool => filled(data_get($row, 'date')))->count()];
        }

        return [...$rows,
            ['label' => 'Written in the 90 days before retrieval', 'value' => (int) ($activity['reviews_last_90_days'] ?? 0)],
            ['label' => 'Owner replies observed', 'value' => (int) ($activity['observed_owner_replies'] ?? 0)],
        ];
    }

    /**
     * One canonical statement of what review evidence exists, shared by HTML and PDF.
     */
    private function reviewEvidenceExplanation(ProspectReport $report, bool $observed): ?string
    {
        if ($observed) {
            return null;
        }

        $distribution = (array) data_get($report->business_snapshot, 'rating_distribution', []);
        $total = (int) array_sum(array_map(fn ($count): int => (int) $count, $distribution));
        $critical = (int) (($distribution['1'] ?? $distribution[1] ?? 0) + ($distribution['2'] ?? $distribution[2] ?? 0));
        $base = 'I could not retrieve individual review text or dates for this listing, so I am not describing review themes, recency or reply speed.';

        if ($total === 0) {
            return $base;
        }

        return $base.' The rating breakdown above covers all '.$total.' ratings Google reports for this listing; it is an aggregate, not a sample of recent reviews.'
            .($critical > 0 ? ' '.$critical.' of them are 1 or 2 stars. Understanding what those customers experienced is the most valuable next step, and I can summarise their themes once review text is retrieved.' : '');
    }

    /**
     * @return array<string, mixed>
     */
    public function postActivity(ProspectReport $report): array
    {
        $activity = (array) data_get($report->business_snapshot, 'post_activity', []);

        return [
            'observed' => (bool) ($activity['observed'] ?? false),
            'sampled_count' => (int) ($activity['sampled_count'] ?? 0),
            'latest_post_age_days' => $activity['latest_post_age_days'] ?? null,
            'recent' => (array) ($activity['recent'] ?? []),
            'limitations' => (array) ($activity['limitations'] ?? []),
            'total_photos' => is_numeric(data_get($report->business_snapshot, 'total_photos')) ? (int) data_get($report->business_snapshot, 'total_photos') : null,
        ];
    }

    /**
     * Honest AI-search-visibility statement. Greplio's current scope is Google
     * Business Profile, so this section reports what is and is not measured.
     *
     * @return array<string, mixed>
     */
    public function aiSearchVisibility(ProspectReport $report): array
    {
        $enabled = (bool) config('services.prospect_intelligence.ai_visibility_enabled', false);

        return [
            'enabled' => $enabled,
            'observations' => $enabled ? (array) data_get($report->business_snapshot, 'ai_search_visibility', []) : [],
            'statement' => $enabled
                ? 'AI search visibility observations are available for this report.'
                : 'This audit measures visibility on Google Maps only. Google Search results and AI assistants (such as ChatGPT or Gemini) are not part of the current Google-first scope, so AI search visibility is not yet measured or claimed.',
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function growthPlan(ProspectReport $report, ?array $plan = null): array
    {
        return array_values(array_filter(
            array_map(
                fn ($week): array => is_array($week) ? [
                    'week' => (int) ($week['week'] ?? 0),
                    'title' => (string) ($week['title'] ?? ''),
                    'detail' => (string) ($week['detail'] ?? ''),
                    'owner' => (string) ($week['owner'] ?? ''),
                    'benefit' => (string) ($week['benefit'] ?? ''),
                    'requires' => (string) ($week['requires'] ?? ''),
                    'actions' => (array) ($week['actions'] ?? []),
                ] : [],
                $plan ?? (array) ($report->management_plan ?? []),
            ),
            fn (array $week): bool => $week !== [] && filled($week['title']),
        ));
    }

    /**
     * Customer-facing Growth Opportunities section. The stored snapshot is
     * preferred; otherwise it is composed deterministically without writes.
     *
     * @return array<string, mixed>
     */
    public function growthOpportunities(ProspectReport $report): array
    {
        $stored = (array) $report->growth_opportunities;

        if ($stored === []) {
            return app(GrowthOpportunityEngine::class)->generate($report, null, null, null, false);
        }

        return app(GrowthOpportunityEngine::class)->reconcilePresentation($stored, $report);
    }

    /**
     * Plain-language factor labels for the opportunity scoring breakdown.
     *
     * @return array<string, string>
     */
    public function growthFactorLabels(): array
    {
        return [
            'business_relevance' => 'Business relevance',
            'local_demand' => 'Local search demand',
            'commercial_intent' => 'Commercial intent',
            'job_value' => 'Potential job value',
            'visibility_gap' => 'Visibility gap',
            'feasibility' => 'Action feasibility',
        ];
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<int, array{group: string, values: array<int, string>}>
     */
    private function groupedAttributes(array $attributes): array
    {
        $groups = [];

        foreach ($attributes as $group => $values) {
            if (! is_array($values) && ! is_string($values)) {
                continue;
            }

            $list = is_array($values) ? $values : [$values];
            $list = array_values(array_filter(array_map('strval', $list), fn (string $value): bool => trim($value) !== ''));

            if ($list !== []) {
                // Provider codes such as has_wheelchair_accessible_entrance are not reader wording.
                $groups[] = ['group' => ucfirst(str_replace('_', ' ', (string) $group)), 'values' => array_map($this->humanAttribute(...), $list)];
            }
        }

        return $groups;
    }

    /**
     * @param  array<int, array<string, mixed>>  $services
     * @return array<int, array<string, mixed>>
     */
    private function serviceRows(array $services): array
    {
        return array_values(array_filter(array_map(
            fn ($service): array => is_array($service) ? [
                'name' => (string) ($service['title'] ?? $service['name'] ?? ''),
                'description' => filled($service['snippet'] ?? $service['description'] ?? null)
                    ? (string) ($service['snippet'] ?? $service['description'])
                    : null,
                'price' => filled($service['price'] ?? null) ? (string) $service['price'] : null,
            ] : ['name' => (string) $service, 'description' => null, 'price' => null],
            $services,
        ), fn (array $service): bool => filled($service['name'])));
    }

    /**
     * @param  array<int, array{group: string, values: array<int, string>}>  $available
     * @param  array<string, mixed>  $unavailable
     * @return array<string, mixed>
     */
    private function accessibility(array $available, array $unavailable): array
    {
        $group = collect($available)->first(fn (array $item): bool => strtolower((string) $item['group']) === 'accessibility');
        $values = $group['values'] ?? [];
        $unavailableValues = is_array($unavailable['accessibility'] ?? null)
            ? array_values(array_map(fn ($key): string => (string) $key, (array) $unavailable['accessibility']))
            : [];

        return [
            'available' => $values,
            'unavailable' => $unavailableValues,
            'observed' => $values !== [] || $unavailableValues !== [],
        ];
    }
}
