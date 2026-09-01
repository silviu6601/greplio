<?php

namespace App\Services\Greplio\Outcomes;

use App\Constants\GreplioAiTask;
use App\Models\Tenant;
use App\Services\Greplio\Ai\GreplioAiRouter;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Step 17A — OPTIONAL executive interpretation for outcome intelligence.
 *
 * Deterministic services remain the authority for every fact, state, and
 * pattern. AI may only phrase a short summary; it can never determine
 * success, causation, comparability, pattern inclusion, or sample validity.
 * Gated off by default; unchanged fingerprint => 0 calls.
 */
class GreplioOutcomeAiSummaryService
{
    public const FORBIDDEN_PHRASES = [
        'caused',
        'resulted in',
        'drove',
        'generated',
        'fixed',
        'solved',
        'because of',
    ];

    public function __construct(
        private GreplioOutcomeIntelligenceService $outcomes,
        private GreplioAiRouter $router,
    ) {}

    /**
     * @param  array<int, int>  $locationIds
     * @return array<string, mixed>
     */
    public function summary(Tenant $tenant, array $locationIds, string $horizon = '90d', ?Carbon $now = null): array
    {
        $now = $now ?? now();
        if (! (bool) config('services.greplio.outcome_intelligence.ai_summary_enabled', false)) {
            return [
                'available' => false,
                'reason' => 'ai_summary_disabled',
                'fingerprint' => $this->outcomes->fingerprint($tenant, $locationIds, $horizon, $now),
            ];
        }

        $portfolio = $this->outcomes->portfolioOutcomes($tenant, $locationIds, $horizon, $now);
        $fingerprint = $this->outcomes->fingerprint($tenant, $locationIds, $horizon, $now);
        $facts = [
            'resolved_stable' => $portfolio['period_summary']['issues_resolved_stable'],
            'reopened' => $portfolio['period_summary']['issues_reopened'],
            'actions_with_outcome_data' => $portfolio['period_summary']['actions_with_outcome_data'],
            'improving' => $portfolio['period_summary']['actions_followed_by_improving'],
            'no_change' => $portfolio['period_summary']['actions_followed_by_no_change'],
            'worsening' => $portfolio['period_summary']['actions_followed_by_worsening'],
            'persistent_issues' => count($portfolio['persistent_issues']),
            'data_maturity' => $portfolio['data_maturity'],
        ];

        $result = $this->router->run(
            GreplioAiTask::MANAGER_REASONING,
            [
                'instruction' => 'Summarize factual outcome intelligence for a Greplio executive. '
                    .'Use only the provided facts. Never claim causation. Prefer "followed by", "observed after", "associated with". '
                    .'Return one short paragraph (max 90 words).',
                'facts' => $facts,
            ],
            ['max_tokens' => 300],
        );
        $validated = $this->validate($result->content);

        return [
            'available' => true,
            'summary' => $validated['text'],
            'fingerprint' => $fingerprint,
            'causality' => 'not_claimed',
            'validation' => $validated['validation'],
            'provider' => $result->provider,
            'model' => $result->model,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function validate(string $text): array
    {
        $lower = mb_strtolower($text);
        $violations = [];
        foreach (self::FORBIDDEN_PHRASES as $phrase) {
            if (str_contains($lower, $phrase)) {
                $violations[] = $phrase;
            }
        }
        if ($violations !== []) {
            Log::warning('greplio.outcome.ai_causal_wording_rejected', ['phrases' => $violations]);

            return ['text' => $text, 'validation' => 'rejected_causal_wording', 'violations' => $violations];
        }

        return ['text' => $text, 'validation' => 'accepted', 'violations' => []];
    }
}
