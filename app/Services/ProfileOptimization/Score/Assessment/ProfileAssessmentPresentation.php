<?php

namespace App\Services\ProfileOptimization\Score\Assessment;

/**
 * The five customer columns for all nineteen areas, in the permanent order,
 * composed from check results for any business. Verified findings come first;
 * what is not verified is said plainly. No area is grouped or hidden.
 */
class ProfileAssessmentPresentation
{
    /** Plain sentences for checks whose own note is not customer wording: [not met, met]. */
    private const SAY = [
        'identity.no_keywords' => ['Your listing name includes a list of services. Check it against your real trading name.', 'Your listing name has no added service terms.'],
        'identity.public_consistency' => ['Your website and listing do not use exactly the same name.', 'Your website uses the same name as your listing.'],
        'categories.primary_accurate' => ['Your primary category does not clearly match your main work.', 'Your primary category matches your main work.'],
        'keywords.natural' => ['Your website page titles read like lists of keywords.', 'Your website wording reads naturally.'],
        'keywords.geographic' => ['Your website does not clearly name the area you serve.', 'Your website names the area you serve.'],
        'keywords.website_content' => ['Your website covers only part of what customers search for.', 'Your website explains the work customers search for.'],
        'description.exists' => ['Your profile has no description.', 'Your profile has a description.'],
        'description.offering_clear' => ['Your description does not plainly say which jobs you do.', 'Your description says what you do.'],
        'description.useful_information' => ['Your description gives little practical information, such as how to get in touch or what to expect.', null],
        'description.compliant_content' => ['Your description makes a claim that cannot be supported.', null],
        'reviews.reply_quality' => ['Your replies are polite but do not respond to what the customer said.', 'Your replies respond to what customers said.'],
        'services.exists' => ['No service list is published.', 'A public service list is visible.'],
        'photos.real_business' => ['The photos we could view do not clearly show your own business or work.', 'The photos we could view appear to show your own business.'],
        'photos.category_coverage' => ['The photos we could view cover only some of the things customers want to see.', 'The photos we could view cover the main things customers want to see.'],
        'photos.sharpness' => ['Some photos are unclear.', null],
        'posts.latest' => ['Your newest visible post is old.', 'You have a recent post.'],
        'website.loads' => ['Your website did not load.', 'Your website loads.'],
        'website.mobile_usable' => ['Parts of your website do not fit a phone screen.', 'Your website fits a phone screen.'],
        'website.readable' => ['Some website text is small on a phone.', null],
        'website.https' => ['Your website does not use a secure connection.', 'Your website uses a secure connection.'],
        'website.no_broken_pages' => ['Some links on your website lead to pages that do not load.', 'The pages we opened load.'],
        'website.performance' => ['Your website was slow to load in our test.', null],
        'website.enquiry_path' => ['It is not obvious how to send an enquiry.', 'Visitors can see how to enquire.'],
        'booking.action_available' => ['No clear way to contact or book was found.', 'Customers can contact you.'],
        'booking.clear_journey' => ['The next step on your website could be clearer.', 'The next step is clear.'],
        'phone.click_to_call' => ['Your website phone number cannot be tapped to call.', 'Visitors can tap your website number to call.'],
        'hours.regular' => ['No opening hours are shown.', 'Your listing shows opening hours.'],
        'address.complete' => ['The listed address looks incomplete.', 'Your listed address is complete.'],
        'address.website_match' => ['Your website shows a different address.', 'Your website shows the same street address.'],
        'service_areas.website_consistency' => ['Your website and listing describe different areas.', 'Your website and listing name the same broad area. No explicit list of areas or radius was seen.'],
        'social.accessible' => ['Some social links on your website did not open.', 'The social links on your website open.'],
    ];

    /** Notes from these checks are measured facts and are shown as they are. */
    private const NOTED = ['phone.website_match', 'reviews.count', 'reviews.rating', 'reviews.new_90', 'reviews.reply_coverage', 'photos.quantity', 'posts.activity_90', 'posts.action_share'];

    /** [why it matters, what is still unverified, what to do when nothing failed] */
    private const AREA = [
        'identity' => ['A clear, recognizable name helps customers know they found the right business.', 'Your real trading name still needs your confirmation.', 'Confirm your trading name.'],
        'categories' => ['The right category helps Google show you to people searching for your kind of work.', 'Additional categories are not fully verified.', 'Confirm which additional categories describe work you really do.'],
        'keywords' => ['Clear wording connects you with people searching for the work you actually do.', 'Matching your wording to customer searches needs your confirmed services.', 'Confirm your services, then describe each one in plain words.'],
        'services' => ['Customers can see whether you do the exact job they need.', 'The public data does not show your full service list.', 'Confirm which services you offer so a list can be prepared.'],
        'description' => ['A clear description helps a customer decide quickly whether to contact you.', 'Some details need your confirmation.', 'Confirm the facts a new description should include.'],
        'reviews' => ['Recent, genuine reviews give customers more reason to trust and choose you.', 'Your review-request process is not confirmed.', 'Ask every recent customer for an honest review.'],
        'phone' => ['One correct number means interested customers can actually reach you.', 'Your preferred contact method is not confirmed.', 'Confirm the number customers should use.'],
        'address' => ['A correct location stops customers going to the wrong place or giving up.', 'Map position and visit arrangements are not verified.', 'Confirm your address and whether customers visit you.'],
        'service_areas' => ['Customers can tell whether you work where they are.', 'The service areas set on your profile cannot be seen publicly.', 'Confirm the towns or neighborhoods you serve.'],
        'hours' => ['Customers know when they can reach you before they try.', 'Holiday hours and real availability are not verified.', 'Confirm your hours, including holidays.'],
        'website' => ['An easy website turns interested visitors into enquiries.', 'Parts of the visitor journey are not verified.', 'Keep contact and service information easy to find on a phone.'],
        'photos' => ['Real photographs help customers judge your work before they contact you.', 'The date of your latest photo cannot be seen publicly.', 'Add recent photos of your own work, premises or team.'],
        'posts' => ['Current updates show customers what you offer now.', 'No posts were returned. That does not prove you have never posted.', 'Confirm whether you post. If not, start with one update about a service you offer.'],
        'products' => ['Customers can see what they can buy before they visit or ask.', 'Your product list cannot be seen publicly.', 'Confirm your main products so a list can be prepared.'],
        'booking' => ['Fewer steps between finding you and contacting you means fewer people give up.', 'Booking and messaging options are not fully verified.', 'Confirm the one action you most want customers to take.'],
        'attributes' => ['Practical details answer questions customers have before they call or visit.', 'Profile attributes are not fully verified.', 'Confirm the practical details that are true for your business.'],
        'social' => ['Genuine social accounts let customers check you out further.', 'Whether these accounts are yours is not confirmed.', 'Tell us which social accounts are yours, if any.'],
        'category_features' => ['Customers of your kind of business look for particular details before choosing.', 'These are assessed in the rows above where public evidence allows.', 'Confirm which of these apply to you.'],
        'integrity' => ['An accurate profile that you control protects how customers find and reach you.', 'Verification and account control cannot be seen publicly.', 'Confirm you control this listing and that no other listing is yours.'],
    ];

    private const ALERT = [
        'integrity.possible_duplicate' => 'Another address or listing appears with your business name. Who controls it is not confirmed.',
        'integrity.verification' => 'Public data shows this listing as unclaimed. Please confirm.',
        'integrity.closure' => 'There is closure or relocation information to check.',
    ];

    /**
     * @param  array<string, mixed>  $result  from ProfileAssessment::assess()
     * @return array<int, array<string, mixed>>
     */
    public function rows(array $result): array
    {
        $rows = [];
        foreach (config('profile_assessment.order') as $number => $key) {
            $area = $result['areas'][$key];
            $records = array_values(array_filter($result['records'], fn (array $r): bool => $r['area'] === $key));
            [$why, $unverified, $confirm] = self::AREA[$key];
            $lost = array_values(array_filter($records, fn (array $r): bool => in_array($r['state'], ['FAIL', 'PARTIAL'], true) && $r['weight'] > 0));
            usort($lost, fn (array $a, array $b): int => $this->lost($b) <=> $this->lost($a));

            $found = [];
            foreach ([...$lost, ...array_filter($records, fn (array $r): bool => $r['state'] === 'PASS' && $r['in_scope'])] as $record) {
                $said = in_array($record['check'], self::NOTED, true)
                    ? preg_replace(['/^1 public reviews/', '/; adjusted for sample size: \d+\.\d+/'], ['1 public review', ''], $record['explanation'])
                    : (self::SAY[$record['check']][$record['state'] === 'PASS' ? 1 : 0] ?? null);
                if ($said !== null && count($found) < 3) {
                    $found[$said] = $said;
                }
            }
            // Observations worth telling the owner even though they cannot settle a check.
            foreach ($records as $record) {
                if ($record['state'] === 'UNKNOWN' && in_array($record['evidence_status'], ['conflict', 'unavailable'], true) && str_starts_with($record['explanation'], 'Your ')) {
                    $found[$record['explanation']] = $record['explanation'];
                }
            }
            $open = array_filter($records, fn (array $r): bool => $r['in_scope'] && $r['state'] === 'UNKNOWN' && ($r['weight'] > 0 || $r['access'] !== 'PUBLIC_OBSERVABLE'));
            $actions = array_slice(array_values(array_unique(array_column($lost, 'improvement'))), 0, 2);
            $action = $actions !== [] ? implode(' ', $actions) : $confirm;
            // Posts that were returned must never be described as "no posts returned".
            if ($key === 'posts' && array_filter($records, fn (array $r): bool => in_array($r['state'], ['PASS', 'PARTIAL', 'FAIL'], true)) !== []) {
                [$unverified, $confirm] = ['Public data shows only a sample of posts, without their publication status.', 'Keep posting current updates.'];
            }
            $coverage = $area['coverage'];
            $row = [
                'number' => $number + 1, 'key' => $key, 'label' => $area['title'], 'status' => $area['status'], 'why' => $why,
                'score' => $area['score'], 'display' => $area['display'], 'band' => $area['band'], 'coverage' => $coverage,
                'value' => $area['display'] === null ? 'Needs verification' : $area['display'].'%',
                'note' => $coverage === null ? '' : ($coverage + 1e-9 >= 100 ? 'All public checks verified' : (int) floor($coverage + 0.5).'% of public checks verified'),
            ];

            // An area judged only on a narrower public question is never shown as "Excellent".
            $assessed = array_filter($records, fn (array $r): bool => $r['weight'] > 0 && in_array($r['state'], ['PASS', 'PARTIAL', 'FAIL'], true));
            if ($area['status'] === 'scored' && $area['display'] >= config('profile_score.incomplete_band.from')
                && $assessed !== [] && array_filter($assessed, fn (array $r): bool => $r['access'] !== 'PUBLIC_PARTIALLY_OBSERVABLE') === []) {
                $row = [...$row, 'band' => config('profile_score.incomplete_band'), 'note' => 'Narrower public check only'];
            }

            if ($area['status'] === 'not_applicable') {
                $row = [...$row, 'value' => 'Not applicable', 'note' => 'Not included in the score'];
                $found = ['This is not expected for your kind of business.'];
                $action = 'No action needed.';
            } elseif ($area['status'] === 'needs_connection') {
                $row['note'] = 'Cannot be seen publicly; needs your Google connection';
                $found[] = $unverified;
            } elseif ($key === 'integrity') {
                $severity = $result['alerts'][0]['severity'] ?? null;
                $duplicate = in_array('integrity.possible_duplicate', array_column($result['alerts'], 'check'), true);
                $row = [...$row, 'value' => match (true) {
                    $severity === 'critical' => 'Action required',
                    $duplicate => 'Potential conflict',
                    $severity !== null => 'Needs confirmation',
                    default => 'Not verified',
                }, 'note' => 'A status, not a score'];
                $found = array_map(fn (array $a): string => self::ALERT[$a['check']] ?? $a['label'].': please confirm.', $result['alerts']);
                $found[] = $unverified;
            } elseif ($key === 'category_features') {
                $features = config('profile_assessment.verticals.'.($result['business']['vertical'] ?? '').'.features', []);
                $row = [...$row, 'value' => $features === [] ? 'Needs verification' : 'Checklist', 'note' => 'Counted within other rows, not twice'];
                $found = [$features === [] ? 'No specific checklist matches your business type yet.' : 'For your kind of business, customers look for: '.implode(', ', array_map(fn (string $f): string => str_replace('_', ' ', $f), $features)).'.', $unverified];
            } elseif ($open !== []) {
                $found[] = $unverified;
            }

            $rows[] = [...$row, 'found' => implode(' ', $found) ?: 'Nothing could be verified from public data.', 'action' => $action];
        }

        return $rows;
    }

    private function lost(array $record): float
    {
        return $record['weight'] * (1 - ($record['ratio'] ?? config("profile_score.points.{$record['state']}")));
    }
}
