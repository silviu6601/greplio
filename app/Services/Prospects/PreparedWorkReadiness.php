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
                default => self::APPLY_NOTE,
            };

            $opportunity['greplio_can_help'] = $help;

            if ($topic !== 'other') {
                // The deterministic help text above already states what exists.
                $opportunity['improvement'] = null;
            }

            if ($topic === 'description' && $states['description']['state'] === 'information_needed') {
                $opportunity['requires_confirmation'] = true;
            }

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
            default => 'other',
        };
    }
}
