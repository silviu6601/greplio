<?php

namespace App\Services\Prospects;

use App\Models\AiBrainFeature;
use App\Services\AiBrain\AiProviderRouter;
use App\Services\AiBrain\BudgetGuard;
use App\Services\AiBrain\PromptRegistryService;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Builds a business-specific 30-day management plan from the actual audit
 * findings. It never advertises future roadmap features as available and
 * never promises ranking or revenue outcomes.
 */
class ManagementPlanService
{
    private const OWNER_LABELS = [
        'greplio_prepares' => 'Greplio prepares, you approve',
        'owner_confirms' => 'You confirm a fact',
        'owner_provides' => 'You provide photos or documents',
        'greplio_monitors' => 'Greplio monitors and reports',
    ];

    public function __construct(
        private readonly AiProviderRouter $router,
        private readonly PromptRegistryService $prompts,
        private readonly BudgetGuard $aiBudgets,
    ) {}

    /**
     * Intelligent prioritisation of the already-ranked, evidence-backed
     * opportunities into a four-week plan. The model only orders and phrases
     * supplied opportunities; code validates every reference and falls back to
     * the deterministic plan when the output is unusable.
     *
     * @param  array<string, mixed>  $business
     * @param  array<string, mixed>  $comparison
     * @param  array<string, mixed>  $visibility
     * @param  array<int, array<string, mixed>>  $opportunities
     * @param  array{country?: string, language?: string}  $market
     * @return array<int, array{week: int, title: string, detail: string, owner: string, benefit: string, requires: string}>
     */
    public function buildIntelligent(array $business, array $comparison, array $visibility, array $opportunities, array $market = []): array
    {
        $fallback = $this->build($business, $comparison, $visibility, ['opportunities' => $opportunities]);
        $opportunities = array_values(array_filter($opportunities, fn ($o): bool => is_array($o) && filled($o['title'] ?? null)));

        if ($opportunities === [] || ! config('services.ai_brain.enabled', true) || ! config('services.prospect_intelligence.ai_enabled', false)) {
            return $fallback;
        }

        $feature = AiBrainFeature::query()->where('key', 'prospect_intelligence')->first();
        $prompt = $feature === null ? null : $this->prompts->activeFor($feature, 'audit_growth_plan');

        if ($feature === null || $prompt === null) {
            return $fallback;
        }

        $refs = [];
        $supplied = [];

        foreach (array_slice($opportunities, 0, 12) as $index => $opportunity) {
            $ref = 'O'.($index + 1);
            $refs[$ref] = true;
            $supplied[] = [
                'ref' => $ref,
                'title' => mb_substr((string) $opportunity['title'], 0, 120),
                'why_it_matters' => mb_substr((string) ($opportunity['why_it_matters'] ?? ''), 0, 240),
                'needs_owner_confirmation' => (bool) ($opportunity['requires_confirmation'] ?? false),
                'greplio_has_prepared_work' => filled($opportunity['improvement'] ?? null)
                    && $opportunity['improvement'] !== 'Confirmation needed before any change is prepared.',
            ];
        }

        $facts = [
            'category' => (string) ($business['category'] ?? ''),
            'rating' => $business['rating'] ?? null,
            'review_count' => $business['review_count'] ?? null,
            'has_website' => filled($business['website'] ?? null),
            'competitors_compared' => count((array) data_get($comparison, 'competitors', [])),
            'maps_queries_observed' => collect((array) data_get($visibility, 'queries', []))->where('status', 'observed')->count(),
            'output_language' => 'English',
        ];
        $parts = $this->prompts->composeParts($prompt, [
            'business_name' => (string) ($business['business_name'] ?? ''),
            'business_facts' => json_encode($facts, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'opportunities' => json_encode($supplied, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);
        $provider = (string) data_get($prompt->model_settings, 'provider', config('services.ai_brain.generation_provider', 'deepseek'));
        $model = data_get($prompt->model_settings, 'model', config('services.ai_brain.generation_model'));
        $reservation = null;

        try {
            $reservation = $this->aiBudgets->reserve($feature, 'audit_growth_plan', $provider, is_string($model) ? $model : null, 2500, projectedInputTokens: 3000, operationCap: 0.05);
            $result = $this->router->run(
                $provider,
                is_string($model) ? $model : null,
                ['instructions' => $parts['system'], 'prompt' => $parts['user']],
                ['schema' => ProspectIntelligenceSchemas::growthPlan(), 'schema_name' => 'audit_growth_plan', 'max_output_tokens' => 2500, 'reasoning_effort' => 'low', 'timeout' => 90],
            );
            $this->aiBudgets->settleSuccess($reservation, $result);
            $plan = $this->validatedPlan((array) $result->structured, $supplied, $refs);

            return $plan ?? $fallback;
        } catch (Throwable $exception) {
            if ($reservation !== null) {
                $this->aiBudgets->settleFailure($reservation, $exception);
            }

            Log::info('Growth plan AI unavailable; deterministic plan used.', ['category' => $exception::class]);

            return $fallback;
        }
    }

    /**
     * @param  array<string, mixed>  $output
     * @param  array<int, array<string, mixed>>  $supplied
     * @param  array<string, bool>  $refs
     * @return array<int, array{week: int, title: string, detail: string, owner: string, benefit: string, requires: string}>|null
     */
    private function validatedPlan(array $output, array $supplied, array $refs): ?array
    {
        $weeks = array_values((array) ($output['weeks'] ?? []));

        if (count($weeks) !== 4) {
            return null;
        }

        $byRef = collect($supplied)->keyBy('ref');
        $plan = [];

        foreach ($weeks as $index => $week) {
            $title = trim((string) ($week['title'] ?? ''));
            $actions = array_values((array) ($week['actions'] ?? []));

            if ($title === '' || mb_strlen($title) > 90 || $actions === [] || count($actions) > 3 || (int) ($week['week'] ?? 0) !== $index + 1) {
                return null;
            }

            $lines = [];
            $owners = [];
            $benefit = '';

            foreach ($actions as $action) {
                $ref = (string) ($action['opportunity_ref'] ?? '');
                $text = trim((string) ($action['action'] ?? ''));
                $owner = (string) ($action['owner'] ?? '');

                if (! isset($refs[$ref]) || $text === '' || mb_strlen($text) > 260 || ! isset(self::OWNER_LABELS[$owner])
                    || ReviewPolicyGuard::violates($text)
                    || preg_match('/guarantee|garant|rank(?:ing)?\s*#?1|number one|will (?:increase|boost|double)|vei (?:crește|dubla)/iu', $text) === 1) {
                    return null;
                }

                $lines[] = $text;
                $owners[$owner] = true;
                $benefit = $benefit !== '' ? $benefit : trim((string) ($action['why'] ?? $byRef[$ref]['why_it_matters'] ?? ''));
            }

            $ownerKeys = array_keys($owners);
            $plan[] = [
                'week' => $index + 1,
                'title' => $title,
                'detail' => implode(' ', $lines),
                'owner' => count($ownerKeys) === 1 ? self::OWNER_LABELS[$ownerKeys[0]] : 'Greplio prepares, you approve',
                'benefit' => mb_substr($benefit, 0, 260),
                'requires' => isset($owners['owner_confirms']) || isset($owners['owner_provides'])
                    ? 'Your answers or materials for the items above.'
                    : 'Your approval before anything is published.',
            ];
        }

        return $plan;
    }

    private function languageName(string $code): string
    {
        return match (strtolower($code)) {
            'ro' => 'Romanian',
            'es' => 'Spanish',
            'de' => 'German',
            'fr' => 'French',
            'it' => 'Italian',
            default => 'American English',
        };
    }

    /**
     * @param  array<string, mixed>  $business
     * @param  array<string, mixed>  $comparison
     * @param  array<string, mixed>  $visibility
     * @param  array<string, mixed>  $deterministic
     * @return array<int, array{week: int, title: string, detail: string, owner: string, benefit: string, requires: string}>
     */
    public function build(array $business, array $comparison, array $visibility, array $deterministic): array
    {
        $category = $this->category($business);
        $opportunities = (array) ($deterministic['opportunities'] ?? []);
        $prepared = $this->prepared($opportunities);
        $confirmations = $this->confirmations($opportunities);
        $observedQueries = collect((array) data_get($visibility, 'queries', []))
            ->filter(fn (array $query): bool => ($query['status'] ?? null) === 'observed')
            ->count();
        $competitorCount = count((array) data_get($comparison, 'competitors', []));
        $reviewBelowMedian = $this->reviewBelowMedian($comparison);
        $topTitle = $this->topOpportunityTitle($opportunities);

        return [
            $this->weekOne($business, $category, $confirmations, $this->titles($opportunities, true)),
            $this->weekTwo($business, $prepared, $confirmations, $this->titles($opportunities, false)),
            $this->weekThree($observedQueries, $competitorCount, $reviewBelowMedian),
            $this->weekFour($prepared, $confirmations, $topTitle),
        ];
    }

    /**
     * @param  array<string, mixed>  $business
     */
    private function weekOne(array $business, string $category, int $confirmations, array $confirmationTitles = []): array
    {
        $gaps = [];

        if (blank($business['description'] ?? null)) {
            $gaps[] = 'prepare a clear description that explains what the business offers and why customers choose it';
        }

        if (blank($business['category'] ?? null)) {
            $gaps[] = 'confirm the most accurate primary category';
        }

        if (blank($business['phone'] ?? null) || blank($business['website'] ?? null) || blank($business['work_hours'] ?? null)) {
            $gaps[] = 'fill in the missing contact details and opening hours that customers need';
        }

        $action = $gaps === []
            ? 'verify the current profile facts so any later change stays accurate'
            : implode(' and ', $gaps);

        return [
            'week' => 1,
            'title' => 'Set the '.$category.' profile foundation',
            'detail' => 'I '.$action.', then ask you to confirm only what the available evidence cannot establish'
                .($confirmationTitles !== [] ? ': '.implode('; ', $confirmationTitles) : '').'.',
            'owner' => 'Greplio prepares, you approve',
            'benefit' => 'A complete, accurate profile makes it easier for customers to recognise the business and get in touch.',
            'requires' => $confirmations > 0
                ? 'Your approval of the few facts that need confirmation.'
                : 'No input needed unless a fact cannot be verified.',
        ];
    }

    /**
     * @param  array<string, mixed>  $business
     */
    private function weekTwo(array $business, int $prepared, int $confirmations, array $preparedTitles = []): array
    {
        if ($prepared > 0) {
            $detail = 'I apply the prepared description, service and category improvements only after your approval, keeping the voice of the business rather than a generic template'
                .($preparedTitles !== [] ? ' (prepared: '.implode('; ', $preparedTitles).')' : '').'.';
        } else {
            $services = collect((array) ($business['services'] ?? $business['service_items'] ?? []))->count();
            $detail = $services === 0
                ? 'I prepare the most relevant services for this type of business and present them for your confirmation before anything is made public.'
                : 'I review the existing services and descriptions and prepare only the specific changes the evidence supports.';
        }

        return [
            'week' => 2,
            'title' => 'Prepare what customers see first',
            'detail' => $detail,
            'owner' => 'Greplio manages after approval',
            'benefit' => 'Relevant services and a clear description help customers understand the offer and decide to contact the business.',
            'requires' => $confirmations > 0
                ? 'Approval of prepared content before anything is published.'
                : 'Approval of the final wording before it goes live.',
        ];
    }

    private function weekThree(int $observedQueries, int $competitorCount, bool $reviewBelowMedian): array
    {
        $parts = ['keep a read-only watch on nearby visibility and reputation signals'];

        if ($observedQueries > 0) {
            $parts[] = 'for the searches where the business was observed';
        }

        if ($competitorCount > 0) {
            $parts[] = 'and compare how the business is doing against nearby competitors';
        }

        if ($reviewBelowMedian) {
            $parts[] = 'while the business asks genuine recent customers for honest reviews, without gating or incentives';
        }

        $detail = 'I '.implode(' ', $parts).', then report what changed and what is worth working on next. I do not claim that any single change causes a ranking improvement.';

        return [
            'week' => 3,
            'title' => 'Strengthen trust and local visibility',
            'detail' => $detail,
            'owner' => 'Greplio monitors and reports',
            'benefit' => 'Better local signals and genuine review momentum give prospective customers more reason to trust the business.',
            'requires' => 'Nothing unless the business chooses to request reviews through its own review-request process.',
        ];
    }

    private function weekFour(int $prepared, int $confirmations, ?string $topTitle): array
    {
        $focus = $topTitle !== null && $topTitle !== ''
            ? ' the clearest next step is '.mb_strtolower($topTitle).'.'
            : '';

        return [
            'week' => 4,
            'title' => 'Review, approve and keep improving',
            'detail' => 'You receive a clear summary of what Greplio prepared, what changed and what needs your decision;'.$focus.' You can approve more work, adjust the plan or pause at any time.',
            'owner' => 'You review, Greplio supports',
            'benefit' => 'You stay in control while Greplio keeps the profile moving forward month to month.',
            'requires' => $confirmations > 0
                ? 'Your decision on the remaining prepared improvements.'
                : 'A quick review of the summary before the next cycle.',
        ];
    }

    /**
     * Titles of the highest-priority findings, either those that need an owner
     * confirmation or those Greplio has already prepared.
     *
     * @param  array<int, array<string, mixed>>  $opportunities
     * @return array<int, string>
     */
    private function titles(array $opportunities, bool $needsConfirmation): array
    {
        return collect($opportunities)
            ->filter(fn (array $opportunity): bool => (bool) ($opportunity['requires_confirmation'] ?? false) === $needsConfirmation
                && filled($opportunity['title'] ?? null)
                && ($needsConfirmation || (filled($opportunity['improvement'] ?? null)
                    && $opportunity['improvement'] !== 'Confirmation needed before any change is prepared.')))
            ->map(fn (array $opportunity): string => mb_substr(trim((string) $opportunity['title']), 0, 80))
            ->unique()
            ->take(3)
            ->values()
            ->all();
    }

    /**
     * @param  array<int, array<string, mixed>>  $opportunities
     */
    private function prepared(array $opportunities): int
    {
        return collect($opportunities)
            ->filter(fn (array $opportunity): bool => ! ($opportunity['requires_confirmation'] ?? false)
                && filled($opportunity['improvement'] ?? null)
                && $opportunity['improvement'] !== 'Confirmation needed before any change is prepared.')
            ->count();
    }

    /**
     * @param  array<int, array<string, mixed>>  $opportunities
     */
    private function confirmations(array $opportunities): int
    {
        return collect($opportunities)
            ->filter(fn (array $opportunity): bool => (bool) ($opportunity['requires_confirmation'] ?? false))
            ->count();
    }

    /**
     * @param  array<int, array<string, mixed>>  $opportunities
     */
    private function topOpportunityTitle(array $opportunities): ?string
    {
        $titles = collect($opportunities)
            ->pluck('title')
            ->filter()
            ->map(fn ($title): string => (string) $title)
            ->values()
            ->all();

        return $titles[0] ?? null;
    }

    /**
     * @param  array<string, mixed>  $business
     */
    private function category(array $business): string
    {
        $category = mb_strtolower(trim((string) (
            $business['category'] ?? $business['primary_category']['displayName'] ?? $business['primary_category']['name'] ?? ''
        )));

        return $category !== '' ? $category : 'business';
    }

    /**
     * @param  array<string, mixed>  $comparison
     */
    private function reviewBelowMedian(array $comparison): bool
    {
        $target = data_get($comparison, 'review_count.target');
        $median = data_get($comparison, 'review_count.competitor_median');

        return is_numeric($target) && is_numeric($median) && (int) $target < (int) $median;
    }
}
