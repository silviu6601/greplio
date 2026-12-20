<?php

namespace App\Services\Prospects;

use App\Models\ProspectReport;

/**
 * The paid manager's monthly value, expressed from the evidence of one audit.
 *
 * Everything here is deterministic: which ongoing responsibilities apply, what
 * Greplio can do today, what the owner must still do, and how progress is
 * checked are all decided by code from the stored findings and prepared work.
 * No AI call is made, so no capability, outcome or measurement can be invented.
 */
class RecurringManagementPlan
{
    /**
     * @param  array{states?: array<string, array{state: string, label: string}>, reply_drafts?: int, post_drafts?: int}  $work
     * @return array{plan: array<string, mixed>, measurement: array<string, mixed>}
     */
    public function build(ProspectReport $report, array $work): array
    {
        $signals = app(GrowthSignals::class)->collect($report);
        $findings = collect($signals['findings'])->keyBy('id');
        $topics = $findings->pluck('topic')->all();
        $fact = fn (string $topic): ?array => $findings->firstWhere('topic', $topic);
        $business = (array) $report->business_snapshot;
        $states = (array) ($work['states'] ?? []);
        $replyDrafts = (int) ($work['reply_drafts'] ?? 0);
        $postDrafts = (int) ($work['post_drafts'] ?? 0);
        $measured = app(LocalVisibilityService::class)->authoritativeScans((array) $report->search_visibility)['current'] !== [];

        return [
            'plan' => [
                'why' => $this->whyItKeepsMattering($topics, $business, $replyDrafts),
                'groups' => $this->groups($topics, $states, $replyDrafts, $postDrafts, $measured, $fact),
                'greplio_does' => [
                    'Research your customers, area and competitors.',
                    'Measure what can be measured and interpret it for your business.',
                    'Prepare descriptions, replies, posts and other work for your approval.',
                    'Check your connected profile for unexpected changes, where Google supports it.',
                    'Report what was done and what changed, without overstating why.',
                ],
                'owner_does' => [
                    'Authorize Google access and approve changes before anything is published.',
                    'Confirm only the facts I cannot read or verify myself.',
                    'Supply your own authentic photos when they are needed.',
                    'Fix operational issues that only you and your team can fix.',
                ],
                'availability' => 'What is running today is this audit, the prepared drafts, and — once your profile is connected — a read-only check for unexpected profile changes. Publishing to Google and automatic monitoring are not running yet, so the plan below says plainly where your part is still needed.',
            ],
            'measurement' => $this->measurement($measured),
        ];
    }

    /**
     * @param  array<int, string>  $topics
     * @param  array<string, mixed>  $business
     */
    private function whyItKeepsMattering(array $topics, array $business, int $replyDrafts): string
    {
        $reasons = [];

        if (array_intersect(['hours', 'contact', 'contact_conflict', 'services', 'description'], $topics) !== []) {
            $reasons[] = 'business details can change or drift out of date';
        }

        if (array_intersect(['unanswered_reviews', 'rating_gap', 'review_momentum', 'recent_complaint'], $topics) !== [] || $replyDrafts > 0) {
            $reasons[] = 'new reviews keep arriving and deserve a reply';
        }

        if (in_array('visibility', $topics, true)) {
            $reasons[] = 'your visibility can only be understood by repeating the same measurement later';
        }

        if (in_array('photos', $topics, true) || blank($business['description'] ?? null)) {
            $reasons[] = 'photos, posts and offers go out of date and need refreshing';
        }

        $reasons[] = 'I need to keep showing you what was actually done and what changed';

        return 'Optimizing your profile once is only the first step. For your business, '
            .($reasons === [] ? 'I keep checking that nothing drifts and that the work stays useful.' : implode('; ', $reasons).'.')
            .' The monthly value is that ongoing attention, not editing every field every month.';
    }

    /**
     * @param  array<int, string>  $topics
     * @param  array<string, array<string, mixed>>  $states
     * @param  \Closure(string): ?array  $fact
     * @return array<int, array<string, mixed>>
     */
    private function groups(array $topics, array $states, int $replyDrafts, int $postDrafts, bool $measured, \Closure $fact): array
    {
        $invitationState = (string) data_get($states, 'review_invitation.state', '');
        $accuracy = [];

        if ($fact('hours')) {
            $accuracy[] = ['text' => 'Keep opening hours visible and flag unexpected changes once your profile is connected.', 'available' => 'Needs your confirmation first', 'measure' => 'Hours shown correctly on your listing.'];
        } else {
            $accuracy[] = ['text' => 'Check that your opening hours stay visible and correct once your profile is connected.', 'available' => 'Read-only check once connected', 'measure' => 'Hours shown correctly on your listing.'];
        }

        if ($fact('contact_conflict')) {
            $accuracy[] = ['text' => 'Watch that the confirmed phone number stays consistent between Google and your website.', 'available' => 'Needs your confirmation first', 'measure' => 'Google and your website show a number you confirmed.'];
        } elseif ($fact('contact')) {
            $accuracy[] = ['text' => 'Watch that your contact details stay present and correct.', 'available' => 'Needs your confirmation first', 'measure' => 'Contact details show on your listing.'];
        }

        $accuracy[] = ['text' => 'Keep what you offer and how it is described accurate as your business changes.', 'available' => 'Prepared for you to publish', 'measure' => 'The description and services reflect what you confirm.'];
        $accuracy[] = ['text' => 'Flag unexpected edits to your connected profile, where Google supports it.', 'available' => 'Available once connected', 'measure' => 'Change detected and reported to you.'];

        return [
            ['id' => 'profile_accuracy', 'title' => 'Keep your profile accurate', 'outcome' => 'Customers see current, correct information instead of guessing.', 'items' => $accuracy],
            ['id' => 'customer_discovery', 'title' => 'Keep checking how customers find you', 'outcome' => 'You learn what changed, without anyone claiming to guarantee a position.', 'items' => [
                ['text' => $measured ? 'Repeat comparable Google Maps measurements after changes are published.' : 'Establish a comparable Google Maps baseline once a measurement is authorized.', 'available' => $measured ? 'Measured once for this audit' : 'Not measured in this audit', 'measure' => 'The same search measured from the same points again.'],
                ['text' => 'Investigate new relevant search terms for your area and category.', 'available' => 'Planned, not running yet', 'measure' => 'New candidate terms documented with their demand where available.'],
                ['text' => 'Watch meaningful competitor changes and turn them into practical suggestions.', 'available' => 'Planned, not running yet', 'measure' => 'A short note on what changed and what, if anything, is worth doing.'],
            ]],
            ['id' => 'content', 'title' => 'Keep your Google content useful and current', 'outcome' => 'A prospective customer sees what it is really like, not an empty or stale profile.', 'items' => [
                ['text' => 'Request the specific real photos that help customers judge your business before visiting.', 'available' => in_array('photos', $topics, true) ? 'Shot list prepared in this report' : 'Planned', 'measure' => 'New authentic photos added to your profile.'],
                ['text' => 'Prepare a current, useful Google post from what your business actually offers.', 'available' => $postDrafts > 0 ? 'Draft prepared in this report' : 'Planned', 'measure' => 'Approved posts published on Google.'],
                ['text' => 'Plan content around what customers ask and what reviews show, not around an arbitrary posting schedule.', 'available' => 'Planned, not running yet', 'measure' => 'A short content plan tied to your confirmed facts.'],
            ]],
            ['id' => 'reputation', 'title' => 'Protect and grow your reputation honestly', 'outcome' => 'Future customers see recent, real feedback and a business that answers.', 'items' => [
                ['text' => 'Draft a personal reply to new reviews for you to review and publish.', 'available' => $replyDrafts > 0 ? $replyDrafts.' prepared in this report' : 'Planned, not running yet', 'measure' => 'New reviews with an owner reply.'],
                ['text' => 'Flag sensitive complaints and recurring themes without treating one comment as proof.', 'available' => 'Planned, not running yet', 'measure' => 'Themes documented with the reviews that support them.'],
                ['text' => 'Support a neutral review-request routine that asks every customer the same way.', 'available' => $invitationState === 'awaiting_review_link' ? 'Invitation prepared in this report' : 'Planned, not running yet', 'measure' => 'A steady stream of recent reviews, whatever each customer says.'],
            ]],
            ['id' => 'reporting', 'title' => 'Show you what was done and what changed', 'outcome' => 'You can judge the service by work and measured changes, not by promises.', 'items' => [
                ['text' => 'Summarize completed work, profile changes, visibility measurements and available customer interactions.', 'available' => 'Monthly report planned', 'measure' => 'A clear monthly summary you can read in minutes.'],
            ]],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function measurement(bool $measured): array
    {
        $work = [
            ['text' => 'Profile changes prepared.', 'status' => 'Available now'],
            ['text' => 'Review replies and Google posts prepared for your approval.', 'status' => 'Available now'],
            ['text' => 'Authentic photo requests completed.', 'status' => 'Available now'],
            ['text' => 'Changes approved, executed and read back.', 'status' => 'Needs connected profile and publishing capability'],
        ];
        $profile = [
            ['text' => 'Comparable Google Maps positions and top-three coverage.', 'status' => $measured ? 'Measured once for this audit' : 'Not measured in this audit'],
            ['text' => 'Review activity and average rating.', 'status' => 'Available from public evidence'],
            ['text' => 'Observed owner-reply coverage.', 'status' => 'Available from public evidence'],
            ['text' => 'Profile information improvements.', 'status' => 'Needs connected profile'],
        ];
        $interactions = [
            ['text' => 'Calls, website clicks and direction requests.', 'status' => 'Available once your Google profile is connected, where Google provides them'],
        ];

        return [
            'intro' => 'Progress is reported in three separate ways so that completed work is not confused with customer behaviour.',
            'groups' => [
                ['title' => 'Work completed', 'measures' => $work],
                ['title' => 'Profile and visibility', 'measures' => $profile],
                ['title' => 'Customer interactions', 'measures' => $interactions],
            ],
            'note' => 'Calls, clicks and direction requests are interactions, not confirmed sales. I will not claim that every change came from Greplio unless the evidence shows it.',
        ];
    }
}
