<?php

namespace App\Services\Prospects;

/**
 * Deterministic reconciliation of report promises with reality.
 *
 * Readiness is derived from the presence of a prepared artifact and from the
 * approved capability catalogue, never from AI wording. Opportunity cards and
 * the growth plan are rewritten so they never say work is ready when no artifact
 * exists, never promise automatic Google edits that are not available, and never
 * schedule preparation of an artifact that is already prepared.
 */
class PreparedWorkReadiness
{
    public const APPLY_NOTE = 'Greplio prepares the change and you approve it. Applying changes to Google automatically is not available yet, so you publish approved items on Google yourself.';

    /**
     * @param  array<string, mixed>  $preparedWork
     * @return array<string, array{state: string, label: string}>
     */
    public function artifactStates(array $preparedWork): array
    {
        $descriptionText = trim((string) data_get($preparedWork, 'description.text', ''));
        $description = $descriptionText === ''
            ? ['state' => 'information_needed', 'label' => 'Information needed']
            : (data_get($preparedWork, 'description.status') === 'ready_for_approval'
                ? ['state' => 'ready_for_approval', 'label' => 'Draft ready for your approval']
                : ['state' => 'needs_confirmation', 'label' => 'Draft needs your confirmation']);

        $posts = (array) data_get($preparedWork, 'google_posts', []);
        $postsReady = $posts !== [] && collect($posts)->every(fn ($post): bool => is_array($post) && ($post['status'] ?? null) === 'ready_for_approval');

        return [
            'description' => $description,
            'services' => filled(data_get($preparedWork, 'services'))
                ? ['state' => 'needs_confirmation', 'label' => 'Suggestions to confirm']
                : ['state' => 'information_needed', 'label' => 'Information needed'],
            'google_posts' => $posts === []
                ? ['state' => 'information_needed', 'label' => 'Information needed']
                : ($postsReady
                    ? ['state' => 'ready_for_approval', 'label' => 'Drafts ready for your approval']
                    : ['state' => 'needs_confirmation', 'label' => 'Drafts need your confirmation']),
            'photo_shot_list' => filled(data_get($preparedWork, 'photo_shot_list'))
                ? ['state' => 'ready_for_owner', 'label' => 'Ready to use']
                : ['state' => 'information_needed', 'label' => 'Information needed'],
            'review_invitation' => filled(data_get($preparedWork, 'review_invitation.text'))
                ? ['state' => 'awaiting_review_link', 'label' => 'Awaiting your verified review link']
                : ['state' => 'information_needed', 'label' => 'Information needed'],
        ];
    }

    /**
     * Public data shows what was not found; it cannot confirm that a private
     * profile field is empty.
     */
    public function evidenceWording(string $text, bool $connected = false): string
    {
        if ($connected) {
            return $text;
        }

        $text = (string) preg_replace('/\s*\((both )?explicitly (empty|unset)\)/iu', ' (not found in public data)', $text);
        $text = (string) preg_replace('/\b(is|are) (explicitly )?(empty|unset)( in (this|the) public snapshot| in the public snapshot)?/iu', '$1 not shown in public data', $text);

        return str_replace(' despite being an expected field', ', although customers expect this', $text);
    }

    /**
     * Drops summary sentences that claim a draft exists when none does.
     *
     * @param  array<string, mixed>  $preparedWork
     */
    public function summary(string $summary, array $preparedWork, bool $connected = false): string
    {
        $sentences = preg_split('/(?<=[.!?])\s+/u', $summary) ?: [];

        if (trim((string) data_get($preparedWork, 'description.text', '')) === '') {
            $sentences = array_filter($sentences, fn (string $sentence): bool => preg_match('/(prepared|drafted|ready)\b.*\bdescription|description\b.*\b(prepared|drafted|ready)/iu', $sentence) !== 1);
        }

        return $this->evidenceWording(implode(' ', $sentences), $connected);
    }

    /**
     * @param  array<int, array<string, mixed>>  $opportunities
     * @param  array<string, mixed>  $preparedWork
     * @return array<int, array<string, mixed>>
     */
    public function opportunities(array $opportunities, array $preparedWork): array
    {
        $states = $this->artifactStates($preparedWork);

        return array_map(function (array $opportunity) use ($states): array {
            $topic = $this->topic($opportunity);
            $help = match ($topic) {
                'description' => $states['description']['state'] === 'ready_for_approval'
                    ? 'I have prepared a draft description below. You review it and publish it on Google; automatic publishing is not available yet.'
                    : 'I need a few facts from you first (see "What I need from you"). I will not write a description from the name and address alone; once you confirm the facts I prepare a draft for your approval.',
                'hours' => 'Tell me your real opening hours (see "What I need from you"). I prepare the exact change for you to approve and apply on Google; automatic updates are not available yet.',
                'photos' => $states['photo_shot_list']['state'] === 'ready_for_owner'
                    ? 'A photography shot list is prepared below. Take the photos that apply to your business; scheduled reminders and automatic uploads are not available yet.'
                    : 'I need to know what your business actually has before I can prepare a photo list.',
                'reviews' => $states['review_invitation']['state'] === 'awaiting_review_link'
                    ? 'A neutral review invitation is prepared below. It is waiting for your verified Google review link, and you send it yourself because automatic sending is not available yet.'
                    : 'Greplio can prepare a neutral review invitation once your profile is connected.',
                'visibility' => 'I measured this once for this report. Ongoing monitoring is not running yet.',
                default => self::APPLY_NOTE,
            };

            $opportunity['greplio_can_help'] = $help;

            foreach (['observed', 'comparison'] as $key) {
                if (is_string($opportunity[$key] ?? null)) {
                    $opportunity[$key] = $this->evidenceWording($opportunity[$key]);
                }
            }

            if ($topic !== 'other') {
                // The deterministic help text above already states what exists.
                $opportunity['improvement'] = null;
            }

            if ($topic === 'description' && $states['description']['state'] === 'information_needed') {
                $opportunity['requires_confirmation'] = true;
                // No draft exists, so no proposed value is shown as one.
                $opportunity['prepared_value'] = null;
            }

            // "Prepared" is claimed only when a draft or list really exists.
            $exists = match ($topic) {
                'description' => $states['description']['state'] === 'ready_for_approval',
                'photos' => $states['photo_shot_list']['state'] === 'ready_for_owner',
                default => false,
            };
            $opportunity['badge'] = match (true) {
                (bool) ($opportunity['requires_confirmation'] ?? false) => 'Needs your input',
                $exists => 'Prepared by Greplio',
                $topic === 'visibility' => 'Measured once',
                default => 'Recommendation',
            };

            return $opportunity;
        }, $opportunities);
    }

    /**
     * @param  array<int, array<string, mixed>>  $plan
     * @param  array<string, mixed>  $preparedWork
     * @return array<int, array<string, mixed>>
     */
    public function growthPlan(array $plan, array $preparedWork): array
    {
        $states = $this->artifactStates($preparedWork);

        return array_map(function (array $week) use ($states): array {
            $sentences = preg_split('/(?<=[.!?])\s+/u', trim((string) ($week['detail'] ?? ''))) ?: [];
            $rewritten = [];

            foreach ($sentences as $sentence) {
                $replacement = $this->replacementSentence($sentence, $states);

                if ($replacement === '') {
                    continue;
                }

                $rewritten[] = $replacement;
            }

            $week['detail'] = implode(' ', array_values(array_unique($rewritten)));

            if (preg_match('/^publish\b/i', (string) ($week['title'] ?? '')) === 1) {
                $week['title'] = 'Approve and apply your improvements';
            }

            return $week;
        }, $plan);
    }

    /**
     * The 30-day plan for a public audit, composed only from the prepared work,
     * the open questions and what Greplio can actually do without a connected
     * profile. AI wording is not used, so no draft or monitoring is claimed
     * that does not exist.
     *
     * @param  array<string, mixed>  $preparedWork
     * @param  array<int, string>  $questionTopics
     * @return array<int, array{week: int, title: string, detail: string, owner: string, benefit: string, requires: string}>
     */
    public function publicPlan(array $preparedWork, array $questionTopics, int $unansweredReviews = 0): array
    {
        $states = $this->artifactStates($preparedWork);
        $week = fn (int $number, string $title, array $detail, string $owner, string $benefit, string $requires): array => [
            'week' => $number, 'title' => $title, 'detail' => implode(' ', array_filter($detail)), 'owner' => $owner, 'benefit' => $benefit, 'requires' => $requires,
        ];

        return [
            $week(1, 'Confirm the facts', [
                $questionTopics === []
                    ? 'Check that the details in this report are still correct.'
                    : 'Answer the questions under “What I need from you”: '.mb_strtolower(implode(', ', $questionTopics)).'.',
            ], 'You', 'Customers and Google get only facts you have confirmed.', 'Your answers.'),
            $week(2, 'Approve and publish your details', [
                $states['description']['state'] === 'ready_for_approval'
                    ? 'Review the description draft I prepared.'
                    : 'From your answers, I prepare a description draft for your approval.',
                in_array('Opening hours', $questionTopics, true) ? 'I also set out your confirmed opening hours exactly as they should appear.' : null,
                'You publish the approved details on Google; automatic publishing is not available yet.',
            ], 'Greplio prepares, you approve and publish', 'Complete details help customers decide to visit.', 'Your approval of the wording.'),
            $week(3, 'Photos and honest reviews', [
                $states['photo_shot_list']['state'] === 'ready_for_owner' ? 'Take the photos on the prepared shot list that apply to you and add them to your Google profile yourself.' : null,
                $states['review_invitation']['state'] === 'awaiting_review_link' ? 'Add your Google review link to the prepared invitation and send it to every eligible customer, whatever their visit was like.' : null,
                $unansweredReviews > 0 ? 'Reply to reviews that have no owner reply, newest first.' : null,
            ], 'You', 'Recent photos and answered reviews help customers judge what to expect.', 'Your photos, review link and replies.'),
            $week(4, 'Check what changed', [
                'Connect your Google profile if you want me to check your changes against it. Ongoing monitoring is not running yet, so a new audit is the way to compare results.',
                'No ranking or revenue result is promised.',
            ], 'You, with Greplio', 'You see whether the published details match what you approved.', 'A connected profile or a new audit.'),
        ];
    }

    /**
     * @param  array<string, array{state: string, label: string}>  $states
     */
    private function replacementSentence(string $sentence, array $states): string
    {
        $text = mb_strtolower($sentence);

        if (preg_match('/invitation|invite.*review|review.*invit/u', $text) === 1
            && preg_match('/\b(draft|prepare|write|create)\b/u', $text) === 1
            && $states['review_invitation']['state'] === 'awaiting_review_link') {
            return 'Use the neutral review invitation already prepared: add your verified Google review link and send it to every eligible customer, whatever their visit was like.';
        }

        if (preg_match('/^please\b/u', $text) === 1 && preg_match('/,\s*so i can (correct|update|apply|publish|change)\b[^.]*\.?$/u', $text) === 1) {
            return preg_replace('/,\s*so i can (correct|update|apply|publish|change)\b[^.]*\.?$/ui', ', so I can prepare the correction for your approval.', trim($sentence)) ?? trim($sentence);
        }

        if (preg_match('/hours/u', $text) === 1 && preg_match('/\b(update|correct|apply|publish|change)\b/u', $text) === 1) {
            return 'Once you confirm your hours, I prepare the exact change for you to approve and apply on Google; automatic updates are not available yet.';
        }

        if (preg_match('/descri/u', $text) === 1 && preg_match('/\b(publish|goes? live|apply|upload)\b/u', $text) === 1 && preg_match('/\bdraft\b/u', $text) !== 1) {
            return 'After you approve the wording, you publish the description on Google; automatic publishing is not available yet.';
        }

        if (preg_match('/photos?/u', $text) === 1 && preg_match('/\b(upload|add|publish)\b/u', $text) === 1 && preg_match('/\bsend\b/u', $text) !== 1) {
            return 'You add the photos you took to your Google profile; automatic uploads are not available yet.';
        }

        return trim($sentence);
    }

    /**
     * @param  array<string, mixed>  $opportunity
     */
    private function topic(array $opportunity): string
    {
        $title = mb_strtolower((string) ($opportunity['title'] ?? ''));

        return match (true) {
            str_contains($title, 'descri') => 'description',
            str_contains($title, 'hour') => 'hours',
            str_contains($title, 'photo') => 'photos',
            str_contains($title, 'review') => 'reviews',
            str_contains($title, 'visibility') => 'visibility',
            default => 'other',
        };
    }
}
