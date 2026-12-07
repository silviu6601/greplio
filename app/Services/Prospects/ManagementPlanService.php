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
     * @return array<int, array{week: int, title: string, detail: string, owner: string}>
     */
    public function build(array $business, array $comparison, array $visibility, array $deterministic): array
    {
        $category = mb_strtolower(trim((string) (
            $business['category'] ?? $business['primary_category']['displayName'] ?? $business['primary_category']['name'] ?? ''
        )));
        $weeks = [];

        $weeks[] = [
            'week' => 1,
            'title' => 'Verify and prepare the profile foundation',
            'detail' => $this->weekOne($business, $category),
            'owner' => 'Greplio prepares, you approve',
        ];

        $weeks[] = [
            'week' => 2,
            'title' => 'Improve what customers see first',
            'detail' => $this->weekTwo($business, $category, $deterministic),
            'owner' => 'Greplio manages after approval',
        ];

        $weeks[] = [
            'week' => 3,
            'title' => 'Strengthen local trust and visibility',
            'detail' => $this->weekThree($business, $comparison, $visibility),
            'owner' => 'Greplio monitors and reports',
        ];

        $weeks[] = [
            'week' => 4,
            'title' => 'Review and decide what comes next',
            'detail' => $this->weekFour($category),
            'owner' => 'You review, Greplio supports',
        ];

        return $weeks;
    }

    /**
     * @param  array<string, mixed>  $business
     */
    private function weekOne(array $business, string $category): string
    {
        $items = [];

        if (blank($business['description'] ?? null)) {
            $items[] = 'prepare a clear description that explains what the business offers and why customers choose it';
        }

        if (blank($business['category'] ?? null)) {
            $items[] = 'confirm the most accurate primary category';
        }

        if (blank($business['phone'] ?? null) || blank($business['website'] ?? null)) {
            $items[] = 'fill in the missing contact details that customers need to reach the business';
        }

        if ($items === []) {
            $items[] = 'verify the current profile facts so any later change stays accurate';
        }

        return 'I '.implode(' and ', $items).', then ask you to confirm anything I could not establish from the available evidence.';
    }

    /**
     * @param  array<string, mixed>  $business
     * @param  array<string, mixed>  $deterministic
     */
    private function weekTwo(array $business, string $category, array $deterministic): string
    {
        $prepared = collect((array) ($deterministic['opportunities'] ?? []))
            ->filter(fn (array $opportunity): bool => ! ($opportunity['requires_confirmation'] ?? false)
                && filled($opportunity['improvement'] ?? null)
                && $opportunity['improvement'] !== 'Confirmation needed before any change is prepared.')
            ->count();

        if ($prepared > 0) {
            return 'I apply the prepared description, service and category improvements only after your approval, keeping the voice of the business rather than a generic template.';
        }

        $services = collect((array) ($business['services'] ?? $business['service_items'] ?? []))->count();

        if ($services === 0) {
            return 'I prepare the most relevant services for this type of business and present them for your confirmation before anything is made public.';
        }

        return 'I review the existing services and descriptions and prepare only the specific changes that the evidence supports.';
    }

    /**
     * @param  array<string, mixed>  $business
     * @param  array<string, mixed>  $comparison
     * @param  array<string, mixed>  $visibility
     */
    private function weekThree(array $business, array $comparison, array $visibility): string
    {
        $queries = collect((array) data_get($visibility, 'queries', []))
            ->filter(fn (array $query): bool => ($query['status'] ?? null) === 'observed')
            ->count();
        $competitors = count((array) data_get($comparison, 'competitors', []));

        return 'I keep a read-only watch on nearby visibility and reputation signals'
            .($queries > 0 ? ' for the searches where the business was observed' : '')
            .($competitors > 0 ? ' and compare how the business is doing against nearby competitors' : '')
            .', then report what changed and what is worth working on next. I do not claim that any single change causes a ranking improvement.';
    }

    private function weekFour(string $category): string
    {
        return 'You receive a clear summary of what Greplio prepared, what changed and what needs your decision. You can approve more work, adjust the plan or pause at any time.';
    }
}
