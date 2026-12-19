<?php

namespace App\Services\Prospects;

use App\Models\ProspectReport;
use Illuminate\Support\Collection;

/**
 * One authoritative, versioned executive business plan for the public Growth
 * Audit.
 *
 * This class does not reason about the business. It composes the opening
 * summary and the 30-day plan from the same Growth Opportunity Engine snapshot,
 * plus the prepared work and the existing business-reading narrative. Every
 * priority and plan action keeps the engine's stable opportunity key so the
 * specialist sections, executive summary and plan cannot drift apart.
 */
class UnifiedGrowthPlan
{
    public const SOURCE = 'growth_opportunity_engine';

    /**
     * @param  array<string, mixed>  $growth  persisted GrowthOpportunityEngine snapshot
     * @param  array{states?: array<string, array{state: string, label: string}>, reply_drafts?: int, post_drafts?: int, ready?: array<int, array<string, mixed>>}  $work
     * @return array{source: string, version: int, snapshot_id: string, summary: array<string, mixed>, weeks: array<int, array<string, mixed>>}
     */
    public function build(ProspectReport $report, array $growth, array $work): array
    {
        $growth = app(GrowthOpportunityEngine::class)->reconcilePresentation($growth, $report);
        $narrative = app(GrowthIntelligence::class)->summary($report, $work);

        return [
            'source' => self::SOURCE,
            'version' => (int) ($growth['rules_version'] ?? GrowthOpportunityEngine::RULES_VERSION),
            'snapshot_id' => (string) ($growth['snapshot']['id'] ?? ''),
            'summary' => $this->summary($report, $growth, $narrative, $work),
            'weeks' => $this->weeks($report, $growth, $work),
        ];
    }

    /**
     * @param  array<string, mixed>  $growth
     * @param  array<string, mixed>  $narrative
     * @param  array<string, mixed>  $work
     * @return array<string, mixed>
     */
    private function summary(ProspectReport $report, array $growth, array $narrative, array $work): array
    {
        $priorities = $this->actionablePriorities($growth)->take(3)->values();
        $questions = $this->questions($growth)->take(3)->values();
        $working = $this->rows($growth, 'working')->take(2)->values();
        $additional = $this->rows($growth, 'additional')->take(6)->values();

        $summaryPriorities = $priorities
            ->map(fn (array $opportunity): array => $this->summaryPriority($opportunity))
            ->all();
        $preparedItems = $this->preparedItems($work);

        return [
            'mode' => 'deterministic',
            'headline' => $this->headline($report, $priorities, $questions, $working),
            'working' => $working->map(fn (array $row): string => (string) ($row['title'] ?? ''))->filter()->values()->all(),
            'priorities' => $summaryPriorities,
            'also' => $additional->map(fn (array $row): string => (string) ($row['title'] ?? ''))->filter()->values()->all(),
            'not_now' => (array) ($narrative['not_now'] ?? []),
            'business' => $narrative['business'] ?? null,
            'journey' => (array) ($narrative['journey'] ?? []),
            'prepared' => $preparedItems,
            'next' => $this->next($summaryPriorities, $preparedItems),
            'history' => (array) ($narrative['history'] ?? []),
        ];
    }

    /**
     * @param  array<string, mixed>  $growth
     * @param  array<string, mixed>  $work
     * @return array<int, array<string, mixed>>
     */
    private function weeks(ProspectReport $report, array $growth, array $work): array
    {
        $priorities = $this->actionablePriorities($growth)->take(3)->values();
        $questions = $this->questions($growth)->take(3)->values();
        $weeks = [];

        $weekOneActions = [];

        if ($report->audit_mode !== 'connected') {
            $weekOneActions[] = [
                'id' => 'connect',
                'ref' => 'connect',
                'title' => 'Connect your Google profile',
                'detail' => 'Connecting first means Greplio can read what Google already holds and you only confirm what is genuinely missing.',
                'owner' => 'You',
                'requires' => 'Your Google authorization.',
                'measure' => 'Your authorized profile is matched to this report.',
                'follow_up' => 'Week 1',
            ];
        }

        if ($questions->isNotEmpty()) {
            $weekOneActions[] = [
                'id' => 'confirm-services',
                'ref' => 'confirm-services',
                'title' => 'Answer the service questions',
                'detail' => 'Confirm whether you offer: '.$questions->map(fn (array $row): string => (string) ($row['offering'] ?? $row['title'] ?? ''))->filter()->implode(', ').'.',
                'owner' => 'You',
                'requires' => 'Your answers.',
                'measure' => 'Owner decisions are recorded and only confirmed services move forward.',
                'follow_up' => 'Week 1',
            ];
        }

        if ($weekOneActions !== []) {
            $weeks[] = ['week' => 1, 'title' => 'Connect and confirm the facts', 'actions' => $weekOneActions];
        }

        $priorityActions = $priorities
            ->map(fn (array $opportunity): array => $this->planAction($opportunity))
            ->all();
        $priorityKeys = $priorities->pluck('opportunity_key')->map(fn ($key): string => (string) $key)->all();
        $preparedOpportunityActions = $this->rows($growth, 'prepared')
            ->reject(fn (array $opportunity): bool => in_array((string) ($opportunity['opportunity_key'] ?? ''), $priorityKeys, true))
            ->filter(fn (array $opportunity): bool => in_array($this->classification($opportunity), ['confirmed_actionable', 'investigation'], true))
            ->map(fn (array $opportunity): array => $this->planAction($opportunity))
            ->all();
        $preparedActions = $this->preparedActions($work);
        $pool = [...array_values($priorityActions), ...array_values($preparedOpportunityActions), ...$preparedActions];

        if ($pool === []) {
            $weeks[] = [
                'week' => 4,
                'title' => 'Check again later',
                'actions' => [[
                    'id' => 'check-later',
                    'ref' => 'check-later',
                    'title' => 'No high-confidence change is needed now',
                    'detail' => 'Greplio did not find a high-confidence opportunity that requires action right now, and will not invent one just to create activity.',
                    'owner' => 'Greplio',
                    'requires' => 'A new audit when the business changes.',
                    'measure' => 'The same checks repeated against fresh evidence.',
                    'follow_up' => 'Later',
                ]],
            ];

            return array_values(array_filter($weeks, fn (array $week): bool => $week['actions'] !== []));
        }

        $weekTwo = array_slice($pool, 0, 3);
        $weekThree = array_slice($pool, 3, 3);
        $deferred = array_slice($pool, 6);

        if ($weekTwo !== []) {
            $weeks[] = [
                'week' => 2,
                'title' => $priorityActions === [] ? 'Use the prepared work' : 'Act on the leading opportunities',
                'actions' => array_values($weekTwo),
            ];
        }

        if ($weekThree !== []) {
            $weeks[] = [
                'week' => 3,
                'title' => 'Continue with the next steps',
                'actions' => array_values($weekThree),
            ];
        }

        $scheduled = [...$weekTwo, ...$weekThree];
        $review = $this->reviewCheck($scheduled);
        $review['deferred'] = array_map(fn (array $item): array => [
            'title' => (string) ($item['title'] ?? ''),
            'detail' => (string) ($item['detail'] ?? ''),
        ], $deferred);
        $weeks[] = $review;

        return array_values(array_filter($weeks, fn (array $week): bool => $week['actions'] !== []));
    }

    /**
     * @param  array<string, mixed>  $work
     * @return array<int, array<string, mixed>>
     */
    private function preparedActions(array $work): array
    {
        $states = (array) ($work['states'] ?? []);
        $replyDrafts = (int) ($work['reply_drafts'] ?? 0);
        $postDrafts = (int) ($work['post_drafts'] ?? 0);
        $actions = [];

        if ($replyDrafts > 0) {
            $actions[] = [
                'id' => 'review_reply_drafts',
                'ref' => 'review_reply_drafts',
                'artifact' => 'review_reply_drafts',
                'title' => $replyDrafts === 1 ? 'Reply to the unanswered review' : 'Reply to the '.$replyDrafts.' unanswered reviews',
                'detail' => 'Edit and publish the '.$replyDrafts.' reply drafts prepared in this report on Google yourself.',
                'benefit' => 'Answered reviews show customers that the business pays attention.',
                'owner' => 'You',
                'requires' => 'Your edits and publishing on Google.',
                'measure' => 'Reviews with an owner reply.',
                'follow_up' => 'Week 4',
            ];
        }

        if ($postDrafts > 0) {
            $actions[] = [
                'id' => 'google_post_drafts',
                'ref' => 'google_post_drafts',
                'artifact' => 'google_post_drafts',
                'title' => 'Publish a prepared Google post',
                'detail' => 'Check the prepared post draft, confirm that what it says is still true, add your own photo and publish it on Google yourself.',
                'benefit' => 'A current, factual post keeps the profile fresh for customers.',
                'owner' => 'You',
                'requires' => 'Your confirmation and a photo.',
                'measure' => 'A current post shown on Google.',
                'follow_up' => 'Week 4',
            ];
        }

        if (($states['review_invitation']['state'] ?? null) === 'awaiting_review_link') {
            $actions[] = [
                'id' => 'review_invitation',
                'ref' => 'review_invitation',
                'artifact' => 'review_invitation',
                'title' => 'Invite honest reviews',
                'detail' => 'Add your Google review link to the prepared neutral invitation and send it to every eligible customer, whatever their visit was like.',
                'benefit' => 'A steady stream of recent, honest reviews helps customers choose.',
                'owner' => 'You',
                'requires' => 'Your Google review link.',
                'measure' => 'Recent reviews that reflect the business as it is now.',
                'follow_up' => 'Week 4',
            ];
        }

        if (($states['photo_shot_list']['state'] ?? null) === 'ready_for_owner') {
            $actions[] = [
                'id' => 'photo_shot_list',
                'ref' => 'photo_shot_list',
                'artifact' => 'photo_shot_list',
                'title' => 'Add current photos',
                'detail' => 'Take the photos on the prepared shot list that apply to your business and add them to your Google profile yourself.',
                'benefit' => 'Authentic, current photos help customers judge the business before they visit.',
                'owner' => 'You',
                'requires' => 'Your own authentic photos.',
                'measure' => 'Recent photos shown on Google.',
                'follow_up' => 'Week 4',
            ];
        }

        return $actions;
    }

    /**
     * @param  array<int, array<string, mixed>>  $scheduled
     * @return array<string, mixed>
     */
    private function reviewCheck(array $scheduled): array
    {
        $titles = collect($scheduled)->pluck('title')->map(fn ($title): string => (string) $title)->filter()->all();
        $measures = collect($scheduled)->pluck('measure')->map(fn ($measure): string => (string) $measure)->filter()->unique()->values()->all();
        $allGreplio = $scheduled !== [] && collect($scheduled)->every(fn (array $item): bool => ($item['owner'] ?? null) === 'Greplio');

        return [
            'week' => 4,
            'title' => 'Check what changed',
            'actions' => [[
                'id' => 'check-results',
                'ref' => 'check-results',
                'title' => 'Check the results',
                'detail' => $titles === []
                    ? 'Confirm that the work is complete and that the supporting evidence is available.'
                    : 'Review the completed items and confirm each result: '.implode('; ', $titles).'.',
                'benefit' => 'You know what changed and whether it is working before deciding what comes next.',
                'owner' => $allGreplio ? 'Greplio' : 'You, with Greplio',
                'requires' => $allGreplio ? 'Access to the measurement evidence.' : 'Completed items and access to the relevant evidence.',
                'measure' => $measures === [] ? 'The checks described with each action above.' : implode('; ', $measures),
                'follow_up' => 'Week 4',
            ]],
        ];
    }

    /**
     * @param  array<string, mixed>  $growth
     * @return Collection<int, array<string, mixed>>
     */
    private function rows(array $growth, string $key): Collection
    {
        return collect((array) ($growth[$key] ?? []))->filter(fn (mixed $row): bool => is_array($row));
    }

    /**
     * @param  array<string, mixed>  $growth
     * @return Collection<int, array<string, mixed>>
     */
    private function actionablePriorities(array $growth): Collection
    {
        return $this->rows($growth, 'priorities')
            ->filter(fn (array $row): bool => in_array($this->classification($row), ['confirmed_actionable', 'measurement_required'], true));
    }

    /**
     * @param  array<string, mixed>  $growth
     * @return Collection<int, array<string, mixed>>
     */
    private function questions(array $growth): Collection
    {
        return $this->rows($growth, 'questions')
            ->filter(fn (array $row): bool => $this->classification($row) === 'owner_confirmation_required');
    }

    /**
     * @param  array<string, mixed>  $opportunity
     */
    private function classification(array $opportunity): string
    {
        return (string) ($opportunity['recommendation_class'] ?? GrowthOpportunityEngine::recommendationClass($opportunity));
    }

    /**
     * @param  array<string, mixed>  $opportunity
     * @return array<string, mixed>
     */
    private function summaryPriority(array $opportunity): array
    {
        return [
            'id' => (string) ($opportunity['opportunity_key'] ?? ''),
            'type' => (string) ($opportunity['type'] ?? ''),
            'title' => (string) ($opportunity['title'] ?? ''),
            'fact' => (string) ($opportunity['summary'] ?? ''),
            'why' => (string) ($opportunity['why_it_matters'] ?? ''),
            'owner' => $this->owner($opportunity),
            'action' => $this->lowerFirst((string) ($opportunity['recommended_improvement'] ?? '')),
            'needs' => $this->needs($opportunity),
            'measure' => $this->measure($opportunity),
            'later' => $this->later($opportunity),
            'priority' => $opportunity['priority'] ?? null,
            'confidence' => $opportunity['confidence'] ?? null,
            'evidence_coverage' => $opportunity['evidence_coverage'] ?? null,
            'recommendation_class' => $this->classification($opportunity),
        ];
    }

    /**
     * @param  array<string, mixed>  $opportunity
     * @return array<string, mixed>
     */
    private function planAction(array $opportunity): array
    {
        return [
            'id' => (string) ($opportunity['opportunity_key'] ?? ''),
            'ref' => (string) ($opportunity['opportunity_key'] ?? ''),
            'title' => (string) ($opportunity['title'] ?? ''),
            'detail' => (string) ($opportunity['recommended_improvement'] ?? $opportunity['summary'] ?? ''),
            'benefit' => (string) ($opportunity['why_it_matters'] ?? ''),
            'owner' => $this->owner($opportunity),
            'requires' => (string) ($this->needs($opportunity) ?? ''),
            'measure' => $this->measure($opportunity),
            'follow_up' => $this->followUp($opportunity),
            'recommendation_class' => $this->classification($opportunity),
        ];
    }

    /**
     * @param  array<string, mixed>  $opportunity
     */
    private function owner(array $opportunity): string
    {
        return match ($opportunity['owner_involvement'] ?? null) {
            'none' => 'Greplio',
            'service_confirmation' => 'You confirm',
            'additional_info' => 'You confirm, Greplio prepares',
            'approval' => 'You approve and publish',
            default => 'You confirm, Greplio prepares',
        };
    }

    /**
     * @param  array<string, mixed>  $opportunity
     */
    private function needs(array $opportunity): ?string
    {
        return match ($opportunity['owner_involvement'] ?? null) {
            'none' => null,
            'service_confirmation' => 'Your answer about whether you offer this',
            'additional_info' => 'A short confirmation of the correct detail',
            'approval' => 'Your approval of the wording',
            default => 'A short confirmation',
        };
    }

    /**
     * @param  array<string, mixed>  $opportunity
     */
    private function measure(array $opportunity): string
    {
        $measurements = (array) ($opportunity['success_measurement'] ?? []);
        $first = (string) ($measurements[0] ?? '');

        if ($first !== '') {
            return $first;
        }

        return (string) data_get($opportunity, 'future_action.description', 'The same checks repeated against fresh evidence.');
    }

    /**
     * @param  array<string, mixed>  $opportunity
     */
    private function later(array $opportunity): string
    {
        return (string) data_get($opportunity, 'future_action.description', 'Checked on the next audit.');
    }

    /**
     * @param  array<string, mixed>  $opportunity
     */
    private function followUp(array $opportunity): string
    {
        $description = mb_strtolower((string) data_get($opportunity, 'future_action.description', ''));

        if (preg_match('/week\s*(\d)/u', $description, $matches) === 1) {
            return 'Week '.max(1, min(4, (int) $matches[1]));
        }

        return 'Week 4';
    }

    /**
     * @param  array<string, mixed>  $work
     * @return array<int, string>
     */
    private function preparedItems(array $work): array
    {
        return collect((array) ($work['ready'] ?? []))
            ->map(fn (array $row): string => trim((string) ($row['item'] ?? '').': '.mb_strtolower((string) ($row['state'] ?? ''))))
            ->filter()
            ->values()
            ->all();
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $priorities
     * @param  Collection<int, array<string, mixed>>  $questions
     * @param  Collection<int, array<string, mixed>>  $working
     */
    private function headline(ProspectReport $report, Collection $priorities, Collection $questions, Collection $working): string
    {
        if ($priorities->isNotEmpty()) {
            return $this->defaultHeadline($report, $priorities->count());
        }

        if ($questions->isNotEmpty()) {
            return 'I found no high-confidence growth opportunity for '.$this->businessName($report).', but I have '.$questions->count().' '.($questions->count() === 1 ? 'question' : 'questions').' only you can answer.';
        }

        if ($working->isNotEmpty()) {
            return 'I found no high-confidence growth opportunity for '.$this->businessName($report).'. '.$working->count().' '.($working->count() === 1 ? 'area is' : 'areas are').' already working and will be monitored.';
        }

        return 'I found no high-confidence growth opportunity that requires a decision right now for '.$this->businessName($report).'.';
    }

    private function defaultHeadline(ProspectReport $report, int $count): string
    {
        return $count === 1
            ? 'One thing is worth doing first for '.$this->businessName($report).'.'
            : 'These '.$count.' things are worth doing first for '.$this->businessName($report).'.';
    }

    private function businessName(ProspectReport $report): string
    {
        return trim((string) $report->business_name) !== '' ? trim((string) $report->business_name) : 'your business';
    }

    /**
     * @param  array<int, array<string, mixed>>  $priorities
     * @param  array<int, string>  $prepared
     */
    private function next(array $priorities, array $prepared): string
    {
        if ($priorities !== []) {
            $first = $priorities[0];

            return 'Start with “'.(string) $first['title'].'”: '.$this->lowerFirst((string) $first['action']);
        }

        if ($prepared !== []) {
            return 'Start with the prepared work in this report, and publish on Google only what you approve.';
        }

        return 'I would check again later rather than invent work. Ongoing monitoring is not running yet.';
    }

    private function lowerFirst(string $text): string
    {
        $text = trim($text);

        if ($text === '') {
            return $text;
        }

        return mb_strtolower(mb_substr($text, 0, 1)).mb_substr($text, 1);
    }
}
