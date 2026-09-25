<?php

namespace App\Filament\Dashboard\Support;

use Filament\Actions\Action;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\HtmlString;

trait HasPageHelp
{
    /**
     * Return a "How it works?" header action with a modal.
     */
    protected function howItWorksAction(): Action
    {
        return Action::make('howItWorks')
            ->label(__('How it works?'))
            ->link()
            ->icon('heroicon-o-question-mark-circle')
            ->modalHeading(__('How it works?'))
            ->modalDescription($this->howItWorksDescription())
            ->modalSubmitAction(false)
            ->modalCancelActionLabel(__('Close'))
            ->modalContent(fn (): HtmlString => new HtmlString(view('filament.dashboard.support.page-help-modal', [
                'content' => $this->howItWorksContent(),
            ])->render()));
    }

    /**
     * Return combined header actions including the help action.
     */
    protected function getHowItWorksHeaderAction(): Action
    {
        return $this->howItWorksAction();
    }

    /**
     * Return a hidden copy of the "How it works?" action. Kept for backward
     * compatibility only. The inline modal no longer depends on Filament Actions.
     */
    protected function getHowItWorksHiddenAction(): Action
    {
        return $this->howItWorksAction()->hidden();
    }

    /**
     * Return an inline HTML link that opens the "How it works?" modal.
     * Append this to getSubheading() for inline-after-subtitle placement.
     */
    public function getInlineHelpLink(): Htmlable
    {
        return new HtmlString(view('filament.dashboard.support.inline-help-trigger', [
            'content' => $this->howItWorksContent(),
        ])->render());
    }

    /**
     * Convenience: wrap a plain-text subheading with the inline help link appended.
     * Returns null when text is null, an Htmlable otherwise.
     */
    public function subheadingWithHelp(?string $text): string|Htmlable|null
    {
        if ($text === null) {
            return null;
        }

        return new HtmlString(e($text).$this->getInlineHelpLink()->toHtml());
    }

    /**
     * Override to return the page key.
     */
    protected function howItWorksContent(): string
    {
        $key = property_exists($this, 'pageHelpKey') ? $this->pageHelpKey : 'default';

        return self::pageHelpContent($key);
    }

    protected function howItWorksDescription(): ?string
    {
        $key = property_exists($this, 'pageHelpKey') ? $this->pageHelpKey : 'default';

        return self::pageHelpDescription($key);
    }

    // ── Help content registry ───────────────────────────────

    public static function pageHelpContent(string $key): string
    {
        $all = self::allHelpContent();

        return $all[$key]['content'] ?? $all['default']['content'];
    }

    public static function pageHelpDescription(string $key): ?string
    {
        $all = self::allHelpContent();

        return $all[$key]['description'] ?? $all['default']['description'];
    }

    /**
     * @return array<string, array{description: string, content: string}>
     */
    private static function allHelpContent(): array
    {
        return [
            'default' => [
                'description' => '',
                'content' => '<p>'.__('This page helps you manage an important part of your Greplio workspace.').'</p>',
            ],
            'dashboard' => [
                'description' => __('Your daily starting point for monitoring reputation, risks, replies, and growth opportunities.'),
                'content' => '<p>'.__('Your dashboard shows setup progress, reputation metrics across locations, risk alerts, pending reply drafts, and growth opportunities — all in one place.').'</p>
<p><strong>'.__('How to use it:').'</strong></p>
<ul>
<li>'.__('Finish setup first — connect locations, configure brand voice, and verify monitoring is active.').'</li>
<li>'.__('Check the priorities section daily for items needing attention.').'</li>
<li>'.__('Use the overview cards to spot trends across all locations.').'</li>
<li>'.__('Use the statistics section to compare your Google rating, review growth and QR scans with the previous period — for all locations and per location.').'</li>
</ul>
<p><strong>'.__('Greplio does not:').'</strong> '.__('publish replies, post to Google, or take automatic actions without your review.').'</p>',
            ],
            'locations' => [
                'description' => __('Manage each business location Greplio monitors.'),
                'content' => '<p>'.__('Each location connects your real Google Business Profile to Greplio reports, review sync, reply drafts, and growth suggestions.').'</p>
<p><strong>'.__('How to use it:').'</strong></p>
<ul>
<li>'.__('Add a location by searching Google Maps or entering details manually.').'</li>
<li>'.__('After adding, setup sync pulls available profile and review data.').'</li>
<li>'.__('Keep location details accurate — Greplio uses them to make relevant suggestions.').'</li>
</ul>
<p><strong>'.__('Example:').'</strong> '.__('A restaurant location enables review monitoring, reputation reports, SEO suggestions, and event post drafts for that specific venue.').'</p>',
            ],
            'hq_reports' => [
                'description' => __('Multi-location comparison for owners and managers.'),
                'content' => '<p>'.__('HQ Reports help owners with multiple locations compare performance side by side.').'</p>
<p><strong>'.__('How to use it:').'</strong></p>
<ul>
<li>'.__('Review rating distribution, reply rates, and review trends per location.').'</li>
<li>'.__('Use for weekly or monthly reporting to spot which locations need coaching or resources.').'</li>
</ul>',
            ],
            'overview' => [
                'description' => __('High-level review health across all locations.'),
                'content' => '<p>'.__('The Overview shows review volume, average rating, and trend direction across all monitored locations.').'</p>
<p><strong>'.__('How to use it:').'</strong></p>
<ul>
<li>'.__('Use it to spot rating drops or review volume changes early.').'</li>
<li>'.__('Compare locations to identify which need attention.').'</li>
<li>'.__('Check it weekly or before team meetings.').'</li>
</ul>
<p><strong>'.__('Greplio does not:').'</strong> '.__('modify reviews, remove negative feedback, or contact reviewers automatically.').'</p>',
            ],
            'alerts' => [
                'description' => __('Issues that need your attention.'),
                'content' => '<p>'.__('Alerts surface reputation issues, monitoring problems, or urgent items across your locations.').'</p>
<p><strong>'.__('How to use it:').'</strong></p>
<ul>
<li>'.__('Check alerts regularly — they flag things that may need immediate action.').'</li>
<li>'.__('Each alert includes a summary and recommended next step.').'</li>
<li>'.__('Dismiss or resolve alerts after addressing the underlying issue.').'</li>
</ul>',
            ],
            'customer_issues' => [
                'description' => __('Reviews that may reveal a real business problem.'),
                /*
                 * Step 26B.2 — the modal is deliberately short: a manager should
                 * read it in one glance, with the one caveat that matters.
                 */
                'content' => '<p>'.__('Customer Issues surfaces reviews that may reveal a real business problem.').'</p>
<ul>
<li>'.__('Greplio found — what appears to have gone wrong.').'</li>
<li>'.__('Pattern — whether similar feedback is recurring.').'</li>
<li>'.__('What to do — the best practical next step.').'</li>
</ul>
<p>'.__('Resolve an issue when it is handled, or move it to Watching if you are still monitoring it.').'</p>
<p><strong>'.__('Good to know:').'</strong> '.__('recommendations help you verify before acting, and do not treat customer claims as proven facts.').'</p>',
            ],
            'reviews_list' => [
                'description' => __('Review imported Google reviews and A.I.-assisted reply drafts.'),
                'content' => '<p>'.__('This page shows imported Google reviews and Greplio\'s A.I.-assisted reply drafts.').'</p>
<p><strong>'.__('How to use it:').'</strong></p>
<ul>
<li>'.__('Read the customer review and the suggested reply carefully.').'</li>
<li>'.__('Adjust the tone if needed to match your brand voice.').'</li>
<li>'.__('When satisfied, copy the reply and use it manually in Google Business Profile.').'</li>
<li>'.__('All replies require your review and manual posting.').'</li>
</ul>
<p><strong>'.__('Example:').'</strong> '.__('For a negative review, check the complaint carefully and avoid promising fixes that are not confirmed.').'</p>
<p><strong>'.__('Greplio does not:').'</strong> '.__('post replies automatically. Confirm accuracy before using any reply.').'</p>',
            ],
            'social_accounts' => [
                'description' => __('Connect provider accounts and map social destinations to Greplio locations.'),
                'content' => '<p>'.__('Social Accounts connects Greplio to Google Business Profiles for future publishing workflows.').'</p>
<p><strong>'.__('How to use it:').'</strong></p>
<ul>
<li>'.__('Connect a Google account.').'</li>
<li>'.__('Discover the locations or Pages that account can manage.').'</li>
<li>'.__('Map each provider destination to the correct Greplio Location.').'</li>
<li>'.__('Verify the selected provider channel before considering the location ready.').'</li>
</ul>
<p><strong>'.__('Greplio does not:').'</strong> '.__('publish posts or review replies in this foundation. Future publishing will use only verified mappings.').'</p>',
            ],
            'reviews' => [
                'description' => __('Review incoming Google reviews and AI-assisted draft replies.'),
                'content' => '<p>'.__('This page shows synced reviews from your connected Google Business Profiles. Greplio can draft reply suggestions based on your Brand Voice settings.').'</p>
<p><strong>'.__('How to use it:').'</strong></p>
<ul>
<li>'.__('Read each review and the AI draft reply if available.').'</li>
<li>'.__('Edit the draft to match your voice and confirm accuracy.').'</li>
<li>'.__('Copy the reply and paste it into Google Business Profile manually.').'</li>
</ul>
<p><strong>'.__('Greplio does not:').'</strong> '.__('publish replies automatically. You review, edit, and publish manually.').'</p>',
            ],
            'reportable_reviews' => [
                'description' => __('Reviews that may conflict with current Google review policies.'),
                'content' => '<p>'.__('Reportable Reviews surfaces reviews that may conflict with current Google review policies.').'</p>
<p>'.__('Greplio shows the policy reason and the evidence it found. A negative review is not reportable simply because it is unfair or damaging.').'</p>
<p><strong>'.__('How to use it:').'</strong></p>
<ul>
<li>'.__('Open a case and read the review, the policy and the evidence Greplio found.').'</li>
<li>'.__('If you agree, open the review in Google to report it there, then mark it as reported so your team keeps one record.').'</li>
<li>'.__('If you disagree, dismiss the case. Replying to the customer is always a separate decision.').'</li>
</ul>
<p>'.__('You always decide whether to report it, and Google decides whether it is removed.').'</p>
<p><strong>'.__('Greplio does not:').'</strong> '.__('report reviews to Google for you, and it never reports or removes a review automatically.').'</p>',
            ],
            'risk_alerts' => [
                'description' => __('Reputation themes needing attention — low ratings, repeated complaints, urgent issues.'),
                'content' => '<p>'.__('Risk Alerts surface patterns like sudden rating drops, repeated complaint topics, or reviews that may harm your reputation if left unaddressed.').'</p>
<p><strong>'.__('How to use it:').'</strong></p>
<ul>
<li>'.__('Check the triage summary to understand the risk at a glance.').'</li>
<li>'.__('Read the full alert for context and recommended actions.').'</li>
<li>'.__('Use the suggested reply guidance as a starting point for your response.').'</li>
</ul>
<p><strong>'.__('Greplio does not:').'</strong> '.__('contact reviewers or post replies automatically.').'</p>',
            ],
            'qr_review_assets' => [
                'description' => __('Create QR codes and print-ready assets for collecting reviews.'),
                'content' => '<p>'.__('QR Review Assets help you generate QR codes linked to your Google review page, ready for print or digital use.').'</p>
<p><strong>'.__('How to use it:').'</strong></p>
<ul>
<li>'.__('Generate a QR asset for each location.').'</li>
<li>'.__('Download and use on table tents, receipts, signage, or email signatures.').'</li>
<li>'.__('Make sure the link goes to the correct review page before printing.').'</li>
</ul>',
            ],
            'review_requests' => [
                'description' => __('Plan and manage review request workflows.'),
                'content' => '<p>'.__('Review Requests help you send approved messaging to real customers, inviting them to share feedback.').'</p>
<p><strong>'.__('How to use it:').'</strong></p>
<ul>
<li>'.__('Set up templates with approved wording first.').'</li>
<li>'.__('Upload or manage recipient lists carefully — only real customers.').'</li>
<li>'.__('Review sending settings before launching any campaign.').'</li>
</ul>
<p><strong>'.__('Greplio does not:').'</strong> '.__('send messages without your review and approval.').'</p>',
            ],
            'location_seo_event_posts' => [
                'description' => __('Local event and opportunity-based Google post drafts.'),
                'content' => '<p>'.__('Greplio finds local events, seasonal moments, and opportunities near your locations and drafts ready-to-review Google post ideas.').'</p>
<p><strong>'.__('How to use it:').'</strong></p>
<ul>
<li>'.__('Review each draft and the event or opportunity it is based on.').'</li>
<li>'.__('Verify event dates, details, and relevance for your business.').'</li>
<li>'.__('Copy approved drafts and publish manually in Google Business Profile.').'</li>
<li>'.__('Dismiss drafts that are not relevant.').'</li>
</ul>
<p><strong>'.__('Greplio does not:').'</strong> '.__('post to Google automatically. Every draft requires your review and manual publishing.').'</p>',
            ],
            'location_seo_suggestions' => [
                'description' => __('Content ideas for what you can publish next on Google.'),
                'content' => '<p>'.__('Suggestions are content ideas Greplio found for what you can publish next — service updates, seasonal posts, local opportunities, and topics grounded in customer review themes.').'</p>
<p><strong>'.__('How to use it:').'</strong></p>
<ul>
<li>'.__('Review each content idea and verify anything uncertain before posting.').'</li>
<li>'.__('Use Create Google post to open the composer with the topic prefilled.').'</li>
<li>'.__('Mark ideas as planned or completed to track progress.').'</li>
</ul>
<p><strong>'.__('Profile health:').'</strong> '.__('missing hours, missing phone, photos, or posting-cadence signals live under Google Profile Health, not here.').'</p>
<p><strong>'.__('Greplio does not:').'</strong> '.__('publish to Google automatically.').'</p>',
            ],
            'content_ideas' => [
                'description' => __('What to post next, why it is worth posting, and what the post should cover.'),
                'content' => '<p>'.__('Content Ideas is Greplio\'s content strategist. It looks at your business information, your verified Google profile, recent customer reviews and local context, then decides the small set of topics genuinely worth posting.').'</p>
<p>'.__('Each location gets one "Post next" idea and up to two more good ideas. Greplio replaces stale ideas as your business changes and remembers what you already used or dismissed, so the same topic does not come back.').'</p>
<p><strong>'.__('How to use it:').'</strong></p>
<ul>
<li>'.__('Open an idea to see why it is worth posting, what the post should cover, the suggested visual and the plain-language basis.').'</li>
<li>'.__('Use Prepare post to open the Google post composer with the location and topic already filled in. Greplio drafts the copy there; you review and publish.').'</li>
<li>'.__('Use later keeps an idea for another day. Dismiss removes it and stops Greplio repeating that topic.').'</li>
</ul>
<p><strong>'.__('Content sources:').'</strong> '.__('your own approved business facts and ideas are managed separately, behind Google Posts → Content sources.').'</p>
<p><strong>'.__('Greplio does not:').'</strong> '.__('invent services, offers or events, or publish anything automatically.').'</p>',
            ],
            'google_profile_health' => [
                'description' => __('One plan per location: what to fix first, why it matters, and what Greplio can do.'),
                'content' => '<p>'.__('Google Profile Health keeps every Google Business Profile accurate, complete and useful to customers. Greplio reviews the verified profile facts once per location and shows the single most valuable thing to fix first, plus a few useful next improvements.').'</p>
<p>'.__('A negative review or a low rating is never a profile health problem, and Greplio never promises rankings.').'</p>
<p><strong>'.__('How to use it:').'</strong></p>
<ul>
<li>'.__('Each row is one location. Open it to see the plan, the reason and the evidence behind it.').'</li>
<li>'.__('Use the action on the fix-first step: Greplio opens the right place, or does the work itself when it can.').'</li>
<li>'.__('Reviews and Google Posts stay in their own workflows; Profile Health links to them instead of duplicating them.').'</li>
</ul>
<p><strong>'.__('Greplio does not:').'</strong> '.__('change profile fields automatically. It tells you exactly what to change in Google, and any plan is refreshed automatically when the profile facts change.').'</p>',
            ],
            'local_visibility' => [
                'description' => __('How customers find each location in sampled local Google searches.'),
                'content' => '<p>'.__('Greplio runs a small set of selected Google searches for each location and records where the business appears in the results.').'</p>
<p>'.__('Each search is measured from two geographic views: near your business and across your area. Results can differ depending on where someone searches from, which is why a business can be easy to find nearby and harder to find further away.').'</p>
<p>'.__('A position is an observation from that sample, not a permanent Google rank, and not every search returns the same result window. When the business is not in the sampled results, Greplio records that it was not seen in this sample rather than guessing a position.').'</p>
<p>'.__('Greplio compares patterns over time (improving, stable or declining) and shows the one thing most worth doing next. Every measurement runs weekly in the background — you never have to trigger it yourself.').'</p>
<p><strong>'.__('Greplio does not:').'</strong> '.__('change your Google profile, publish anything, or promise that a change will improve your ranking.').'</p>',
            ],
            'growth_and_issues' => [
                'description' => __('Review growth opportunities, recurring customer issues, prepared actions, and observed outcomes.'),
                'content' => '<p>'.__('Growth & Issues combines the review growth manager, durable business issues, prepared internal actions, and like-for-like outcome windows. Every number comes from stored review and manager evidence.').'</p>
<p><strong>'.__('How to use it:').'</strong></p>
<ul>
<li>'.__('Review the growth priority and approve prepared campaigns when ready.').'</li>
<li>'.__('Work the operational staff tasks created from recurring issues.').'</li>
<li>'.__('Outcomes compare like-for-like windows and never claim causation.').'</li>
</ul>
<p><strong>'.__('Greplio does not:').'</strong> '.__('send review requests, publish posts, or modify Google without your approval.').'</p>',
            ],
            'hq_intelligence' => [
                'description' => __('Portfolio status, priority locations, cross-location issues, peer benchmarks, and proof of value across all locations.'),
                'content' => '<p>'.__('HQ Intelligence aggregates the existing specialized managers into one factual portfolio view: which locations need attention, which patterns recur across locations, what Greplio prepared/completed, and what was externally verified.').'</p>
<p><strong>'.__('How to use it:').'</strong></p>
<ul>
<li>'.__('Review the bounded HQ priority list (max 5) and open the deep-linked workflow.').'</li>
<li>'.__('Use peer benchmarks to spot below-median locations without shaming language.').'</li>
<li>'.__('Proof of value keeps prepared, executed, verified, and outcome distinct — never claims causation.').'</li>
</ul>
<p><strong>'.__('Greplio does not:').'</strong> '.__('score locations, invent outcomes, or attribute results without real evidence.').'</p>',
            ],
            'location_growth_plans' => [
                'description' => __('Approved promotion guardrails for a location.'),
                'content' => '<p>'.__('A Growth Plan tells Greplio what each location is actually allowed to promote — real services, products, offers, and events.').'</p>
<p><strong>'.__('How to use it:').'</strong></p>
<ul>
<li>'.__('Add only services, products, offers, and events that are real and approved.').'</li>
<li>'.__('Greplio uses this as guardrails — it will not invent things not in your plan.').'</li>
<li>'.__('An empty plan means fewer approved things for Greplio to safely recommend.').'</li>
<li>'.__('Starter ideas are suggestions only — you must approve them before they become guardrails.').'</li>
</ul>
<p><strong>'.__('Example:').'</strong> '.__('A restaurant adds "private dining, rooftop events, brunch menu, live jazz Fridays" so Greplio can suggest relevant post ideas without making things up.').'</p>',
            ],
            'staff_tasks' => [
                'description' => __('Operational reputation tasks for your team.'),
                'content' => '<p>'.__('Staff Tasks track reputation-related work items — things like replying to a flagged review, updating profile info, or taking photos.').'</p>
<p><strong>'.__('How to use it:').'</strong></p>
<ul>
<li>'.__('Assign tasks to team members.').'</li>
<li>'.__('Track status from open to completed.').'</li>
<li>'.__('Use it to make sure nothing falls through the cracks.').'</li>
</ul>',
            ],
            'notifications' => [
                'description' => __('System and user notifications about important activity.'),
                'content' => '<p>'.__('Greplio sends notifications when important things happen — new reviews, alert updates, sync completions, and more.').'</p>
<p><strong>'.__('How to use it:').'</strong></p>
<ul>
<li>'.__('Check this page to see recent notifications.').'</li>
<li>'.__('Click through to the relevant page for more detail.').'</li>
<li>'.__('Configure your notification preferences to control what you receive.').'</li>
</ul>',
            ],
            'users' => [
                'description' => __('Manage team members who access Greplio.'),
                'content' => '<p>'.__('Control who can access your Greplio workspace and what they can do.').'</p>
<p><strong>'.__('How to use it:').'</strong></p>
<ul>
<li>'.__('Add team members who need access to manage locations or reviews.').'</li>
<li>'.__('Assign roles to control permissions — not everyone needs full access.').'</li>
<li>'.__('Remove access when someone leaves the team.').'</li>
</ul>',
            ],
            'invitations_create' => [
                'description' => __('Invite a team member and set up their workspace and location access.'),
                'content' => '<p>'.__('Use this page to invite a teammate to your Greplio workspace.').'</p>
<p><strong>'.__('Workspace role:').'</strong> '.__('The workspace role controls their general permissions — what they can do across the whole workspace.').'</p>
<p><strong>'.__('Location access:').'</strong> '.__('Selected locations control which location tasks and notifications they can see. Assigned staff only receive tasks and notifications for locations they are assigned to.').'</p>
<p><strong>'.__('Working Hours:').'</strong> '.__('After they accept the invitation, working hours can be configured in Working Hours.').'</p>
<p><strong>'.__('Greplio does not:').'</strong> '.__('post replies or publish content automatically from this page.').'</p>',
            ],
            'invitations' => [
                'description' => __('Invite new team members to Greplio.'),
                'content' => '<p>'.__('Send invitations to bring new team members into your Greplio workspace.').'</p>
<p><strong>'.__('How to use it:').'</strong></p>
<ul>
<li>'.__('Enter the email address and assign a role.').'</li>
<li>'.__('The recipient receives an invitation link to join.').'</li>
<li>'.__('Pending invitations can be resent or cancelled.').'</li>
</ul>',
            ],
            'brand_voice' => [
                'description' => __('Define how AI drafts should sound to match your business.'),
                'content' => '<p>'.__('Brand Voice settings help Greplio\'s AI generate replies and post drafts that match your business personality.').'</p>
<p><strong>'.__('How to use it:').'</strong></p>
<ul>
<li>'.__('Add examples of how you actually reply to customers.').'</li>
<li>'.__('Set tone, style, and guidelines that match your brand.').'</li>
<li>'.__('AI drafts will follow these guidelines — but always review before using.').'</li>
</ul>
<p><strong>'.__('Example:').'</strong> '.__('A friendly casual restaurant might use warm, conversational tone. A medical practice might prefer professional and reassuring.').'</p>',
            ],
            'notification_preferences' => [
                'description' => __('Control which alerts and updates you receive.'),
                'content' => '<p>'.__('Choose what Greplio notifies you about — new reviews, risk alerts, sync completions, and more.').'</p>
<p><strong>'.__('How to use it:').'</strong></p>
<ul>
<li>'.__('Turn on notifications for things you need to act on.').'</li>
<li>'.__('Turn off notifications that create noise.').'</li>
<li>'.__('Changes apply to your account only.').'</li>
</ul>',
            ],
            'staff_working_schedules' => [
                'description' => __('Set when each team member normally works.'),
                'content' => '<p>'.__('Working Hours record when each team member normally works — their working days, hours and timezone. Greplio uses these hours when it sends that person location alerts, and to plan team routines.').'</p>
<p><strong>'.__('How to use it:').'</strong></p>
<ul>
<li>'.__('Add a schedule for each staff member who should receive location alerts during their working hours.').'</li>
<li>'.__('Choose their timezone — Greplio defaults to the app timezone if you leave it empty.').'</li>
<li>'.__('Enable the days they work and set start/end times for each enabled day.').'</li>
<li>'.__('Leave the schedule disabled (Active = No) if you want to pause it without deleting.').'</li>
</ul>
<p><strong>'.__('Important:').'</strong> '.__('If a staff member has no active schedule, Greplio sends their notifications at any time. Workspace admins, tenant-wide alerts and critical alerts are never restricted by a schedule.').'</p>
<p><strong>'.__('Quiet hours:').'</strong> '.__('Non-urgent notifications are also held between 22:00 and 08:00 in your workspace timezone; critical alerts always go through. Channels and categories are managed in Notifications.').'</p>',
            ],
            'advanced_monitoring' => [
                'description' => __('Configure deeper monitoring options.'),
                'content' => '<p>'.__('Advanced Monitoring lets you fine-tune how Greplio watches your online presence.').'</p>
<p><strong>'.__('How to use it:').'</strong></p>
<ul>
<li>'.__('Review available monitoring options carefully.').'</li>
<li>'.__('Only enable settings you understand and need.').'</li>
<li>'.__('Changes may affect how often data is checked and what alerts are generated.').'</li>
</ul>',
            ],
            'monthly_review' => [
                'description' => __('Your monthly value review.'),
                'content' => '<p>'.__('Each month Greplio keeps a factual review of what it watched, prepared and completed for your locations.').'</p>
<p><strong>'.__('How to use it:').'</strong></p>
<ul>
<li>'.__('Open the latest review to see what changed and what Greplio prepared.').'</li>
<li>'.__('Use previous reviews to show value over time to an owner, HQ or a client.').'</li>
</ul>',
            ],
            'location_groups' => [
                'description' => __('Group locations and scope access.'),
                'content' => '<p>'.__('Location Groups let you organise locations and give regional managers access to only the locations they handle.').'</p>
<p><strong>'.__('How to use it:').'</strong></p>
<ul>
<li>'.__('Group locations by region, brand, or team.').'</li>
<li>'.__('Use groups when you assign location access to a teammate.').'</li>
</ul>',
            ],
            'trust_activity' => [
                'description' => __('A factual history of what Greplio did.'),
                'content' => '<p>'.__('Trust & Activity is a read-only history of what Greplio observed, prepared, approved and completed. It contains no scores and no estimates — only real lifecycle facts.').'</p>
<p><strong>'.__('How to use it:').'</strong></p>
<ul>
<li>'.__('Filter by activity type, event type or date range to answer "what happened?".').'</li>
<li>'.__('Use it to verify that a reply, post or follow-up was actually completed.').'</li>
</ul>',
            ],
            'setup_go_live' => [
                'description' => __('Get your locations ready and turn Greplio on.'),
                'content' => '<p>'.__('Setup & Go-Live checks that each location is ready, then activates Greplio monitoring for the ones you choose.').'</p>
<p><strong>'.__('How to use it:').'</strong></p>
<ul>
<li>'.__('Review readiness for every location, including Google connection and review link.').'</li>
<li>'.__('Import locations in bulk if you manage several at once.').'</li>
<li>'.__('Activate monitoring when a location is ready — you can add more later.').'</li>
</ul>',
            ],
            'customer_data_sources' => [
                'description' => __('Connect outside data feeds to Greplio.'),
                'content' => '<p>'.__('Customer Data Sources let Greplio receive legitimate customer or visit data from a system you already use, so follow-up can reach the right people.').'</p>
<p><strong>'.__('How to use it:').'</strong></p>
<ul>
<li>'.__('Create a connection and copy the access token once — it is shown only at creation.').'</li>
<li>'.__('Map external location keys to your Greplio locations so events land in the right place.').'</li>
<li>'.__('Revoke a connection at any time to stop the feed.').'</li>
</ul>',
            ],
            'review_sources' => [
                'description' => __('Map extra review platforms to your locations.'),
                'content' => '<p>'.__('Review Sources record which review platforms belong to each location so Greplio can add reputation intelligence beyond Google.').'</p>
<p><strong>'.__('How to use it:').'</strong></p>
<ul>
<li>'.__('Add the platform, the external profile ID and its URL for a location.').'</li>
<li>'.__('Google remains the primary channel — extra sources are read-only in this version.').'</li>
</ul>',
            ],
            'autonomy' => [
                'description' => __('Choose what Greplio may do without you.'),
                'content' => '<p>'.__('Autonomy decides which steps Greplio may prepare or run on its own, and which always wait for a human. Nothing is ever published to Google or sent to a customer without the approval you choose here.').'</p>
<p><strong>'.__('How to use it:').'</strong></p>
<ul>
<li>'.__('Keep public actions on approval while you build trust in the drafts.').'</li>
<li>'.__('Loosen a setting only for work you are comfortable running automatically.').'</li>
</ul>',
            ],
            'reports' => [
                'description' => __('What happened, what Greplio prepared, and what changed.'),
                'content' => '<p>'.__('Reports shows the latest report Greplio generated, the history of earlier reports, outcomes over time, and portfolio priorities for multi-location workspaces.').'</p>
<p><strong>'.__('How to use it:').'</strong></p>
<ul>
<li>'.__('Read the latest report, or generate one for a daily, weekly, monthly or custom period.').'</li>
<li>'.__('Use History to open any earlier report.').'</li>
<li>'.__('Reports are generated automatically and delivered to the people responsible for each location.').'</li>
</ul>',
            ],
            'billing' => [
                'description' => __('Plan, invoices, and payment management.'),
                'content' => '<p>'.__('Manage your Greplio subscription, review invoices, and update payment details.').'</p>
<p><strong>'.__('How to use it:').'</strong></p>
<ul>
<li>'.__('View your current plan and usage.').'</li>
<li>'.__('Download past invoices.').'</li>
<li>'.__('Update payment method as needed.').'</li>
</ul>',
            ],
            'setup_greplio' => [
                'description' => __('Step-by-step guide to get Greplio working for you.'),
                'content' => '<p>'.__('Setup Greplio walks you through connecting locations, configuring brand voice, creating QR assets, and setting up your team — everything needed to make Greplio useful.').'</p>
<p><strong>'.__('How to use it:').'</strong></p>
<ul>
<li>'.__('Follow the steps in order for the smoothest experience.').'</li>
<li>'.__('Each completed step unlocks more of Greplio\'s capabilities.').'</li>
<li>'.__('You can return anytime to finish remaining steps.').'</li>
</ul>',
            ],
            'how_greplio_works' => [
                'description' => __('Understand how Greplio helps manage your online reputation.'),
                'content' => '<p>'.__('Greplio connects to your Google Business Profiles, syncs reviews and profile data, and provides AI-assisted drafts and suggestions — all designed to be reviewed and published by you, never automatically.').'</p>
<p><strong>'.__('Core workflow:').'</strong></p>
<ul>
<li><strong>'.__('Connect').'</strong> — '.__('Add your locations so Greplio can monitor them.').'</li>
<li><strong>'.__('Sync').'</strong> — '.__('Greplio pulls in reviews, profile data, and local signals.').'</li>
<li><strong>'.__('Review').'</strong> — '.__('Check drafts, suggestions, and alerts.').'</li>
<li><strong>'.__('Publish').'</strong> — '.__('You copy, edit, and post manually.').'</li>
</ul>
<p><strong>'.__('Greplio never:').'</strong> '.__('posts to Google, publishes replies, reports reviews, or changes your profile automatically.').'</p>',
            ],
        ];
    }
}
