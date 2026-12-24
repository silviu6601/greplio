<?php

namespace App\Services\ProfileOptimization\Score\Assessment;

/**
 * The five customer columns, composed from check results for any business.
 * Verified findings come first; what is not verified is said plainly.
 */
class ProfileAssessmentPresentation
{
    /** Plain sentences for checks whose own note is not customer wording: [not met, met]. */
    private const SAY = [
        'identity.no_service_list' => ['Your listing name includes a list of services, which may break Google’s naming rules.', null],
        'categories.primary_accurate' => ['Your primary category does not clearly match your main work.', 'Your primary category matches your main work.'],
        'keywords.natural' => ['Your website page titles read like lists of keywords.', null],
        'keywords.geographic' => ['Your website does not clearly name the area you serve.', 'Your website names the area you serve.'],
        'keywords.website_content' => ['Your website covers only part of what customers search for.', null],
        'description.exists' => ['Your profile has no description.', null],
        'description.offering_clear' => ['Your description does not plainly say which jobs you do.', 'Your description says what you do.'],
        'description.useful_information' => ['It gives little practical information, such as how to get a quote.', null],
        'description.compliant_content' => ['It makes a claim that cannot be supported.', null],
        'reviews.reply_quality' => ['Your replies are polite but do not respond to what the customer said.', 'Your replies respond to what customers said.'],
        'services.exists' => ['No service list is published.', 'A service list is published.'],
        'photos.real_business' => ['The photos we could view do not clearly show your own business or work.', 'The photos we could view show your own business.'],
        'photos.sharpness' => ['Some photos are unclear.', null],
        'posts.latest' => ['Your newest visible post is old.', 'You have a recent post.'],
        'website.loads' => ['Your website did not load.', 'Your website loads.'],
        'booking.action_available' => ['No clear way to contact or book was found.', 'Customers can contact you.'],
        'booking.clear_journey' => ['The next step on your website could be clearer.', null],
        'hours.regular' => ['No opening hours are shown.', 'Your listing shows opening hours.'],
    ];

    /** Notes from these checks are measured facts and are shown as they are. */
    private const NOTED = ['phone.website_match', 'reviews.count', 'reviews.rating', 'reviews.new_90', 'reviews.reply_coverage', 'reviews.reply_timing', 'photos.quantity', 'posts.activity_90', 'posts.action_share'];

    /** Unverified checks whose note is still worth telling the owner, with the question to answer. */
    private const ASK = [
        'services.exists' => null,
        'hours.emergency' => 'Confirm whether general hours and emergency availability are the same, and add holiday hours.',
    ];

    /** What to say when an area has checks that could not be verified. */
    private const UNVERIFIED = [
        'categories' => 'Additional categories are not verified.', 'services' => 'The public data does not show a service list.',
        'products' => 'The public data does not show a product list.', 'keywords' => 'Matching to customer searches needs your confirmed services.',
        'description' => 'Some details need your confirmation.', 'contact' => 'Address setup and service areas are not verified.',
        'hours' => 'Holiday hours and real availability are not verified.', 'reviews' => 'Your review-request process is not confirmed.',
        'photos' => 'The latest photo date could not be verified.', 'posts' => 'No posts were available. That does not prove you have never posted.',
        'actions' => 'Profile attributes and social links are not verified.',
    ];

    private const CONFIRM = [
        'categories' => 'Confirm your additional categories.', 'services' => 'Confirm which services you offer so a list can be prepared.',
        'products' => 'Confirm your products so a list can be prepared.', 'keywords' => 'Confirm your services, then describe each one on your website.',
        'description' => 'Confirm the facts a new description should include.', 'contact' => 'Confirm your address setup and the areas you serve.',
        'hours' => 'Confirm your hours, including holidays.', 'reviews' => 'Ask every recent customer for an honest review.',
        'photos' => 'Send recent photos of your own work.', 'posts' => 'Confirm whether you post. If not, start with one update about a service you offer.',
        'actions' => 'Confirm which attributes and social accounts are yours.',
    ];

    /**
     * @param  array<string, mixed>  $result  from ProfileAssessment::assess()
     * @return array<int, array<string, mixed>>
     */
    public function rows(array $result): array
    {
        $rows = [];
        foreach ($result['categories'] as $key => $category) {
            $records = array_values(array_filter($result['records'], fn (array $r): bool => config("profile_assessment.areas.{$r['area']}.parent") === $key));
            $lost = array_values(array_filter($records, fn (array $r): bool => in_array($r['state'], ['FAIL', 'PARTIAL'], true) && $r['weight'] > 0));
            usort($lost, fn (array $a, array $b): int => $this->lost($b) <=> $this->lost($a));

            $found = [];
            foreach ([...$lost, ...array_filter($records, fn (array $r): bool => $r['state'] === 'PASS')] as $record) {
                $said = in_array($record['check'], self::NOTED, true)
                    ? preg_replace(['/^1 public reviews/', '/; adjusted for sample size: \d+\.\d+/'], ['1 public review', ''], $record['explanation'])
                    : (self::SAY[$record['check']][$record['state'] === 'PASS' ? 1 : 0] ?? null);
                if ($said !== null && count($found) < 3) {
                    $found[$said] = $said;
                }
            }
            $unknown = array_filter($records, fn (array $r): bool => $r['state'] === 'UNKNOWN' && $r['weight'] > 0);
            if ($category['status'] === 'not_applicable') {
                $found = ['This is not expected for your kind of business.'];
            } elseif ($unknown !== []) {
                $found[] = self::UNVERIFIED[$key];
            }
            $ask = [];
            foreach ($records as $record) {
                if (array_key_exists($record['check'], self::ASK) && $record['state'] === 'UNKNOWN' && in_array($record['evidence_status'], ['conflict', 'unavailable'], true) && str_starts_with($record['explanation'], 'Your ')) {
                    $found[] = $record['explanation'];
                    $ask[] = self::ASK[$record['check']];
                }
            }
            $ask = array_values(array_filter($ask));
            $actions = array_slice(array_values(array_unique(array_column($lost, 'improvement'))), 0, 2);

            $rows[] = [
                'key' => $key, 'label' => $category['label'], 'status' => $category['status'], 'display' => $category['display'],
                'band' => $category['band'], 'coverage' => $category['coverage'], 'weight' => $category['weight'], 'score' => $category['score'],
                'found' => implode(' ', $found) ?: 'Nothing could be verified from public data.',
                'why' => $category['why'],
                'action' => match (true) {
                    $category['status'] === 'not_applicable' => 'No action needed.',
                    $actions !== [] => implode(' ', $actions),
                    default => $ask[0] ?? self::CONFIRM[$key],
                },
            ];
        }

        // Scored areas first, weakest first; then unverified by weight; then not applicable.
        $group = fn (array $row): int => $row['status'] === 'not_applicable' ? 2 : ($row['score'] === null ? 1 : 0);
        usort($rows, fn (array $a, array $b): int => [$group($a), $a['score'] ?? -$a['weight']] <=> [$group($b), $b['score'] ?? -$b['weight']]);

        return $rows;
    }

    private function lost(array $record): float
    {
        return $record['weight'] * (1 - ($record['ratio'] ?? config("profile_score.points.{$record['state']}")));
    }
}
