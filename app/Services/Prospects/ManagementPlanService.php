<?php

namespace App\Services\Prospects;

/**
 * Builds a business-specific 30-day management plan from the actual audit
 * findings. It never advertises future roadmap features as available and
 * never promises ranking or revenue outcomes.
 */
class ManagementPlanService
{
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
