<?php

namespace App\Services\Greplio\LocationSeoSuggestions;

use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

class RuleBasedLocationSeoGenerator implements LocationSeoAiGeneratorInterface
{
    /**
     * @param  array<string, mixed>  $input
     * @return array<int, array<string, mixed>>
     */
    public function generate(array $input): array
    {
        $suggestions = [];
        $daysSinceLatestPost = data_get($input, 'post_cadence.days_since_latest_post');

        if ($daysSinceLatestPost === null || (int) $daysSinceLatestPost >= 14) {
            $suggestions[] = $this->package($input, [
                'type' => 'google_post',
                'priority' => (int) ($daysSinceLatestPost ?? 999) >= 30 ? 'high' : 'medium',
                'title' => 'Publish a fresh Google Business Profile update',
                'summary' => 'Create a timely post around real services, customer questions, or seasonal context.',
                'post_title' => 'This week at '.$this->businessName($input),
                'angle' => 'share a quick update about a popular service, a recent customer praise topic, or what customers can expect this week',
                'cta' => 'Call or visit us today',
                'posting_date' => now()->addDay()->toDateString(),
                'reason' => 'No recent Business Profile post was found in the synced public updates.',
                'evidence' => [['source' => 'post_cadence', 'detail' => 'Days since latest post: '.($daysSinceLatestPost ?? 'unknown')]],
            ]);
        }

        if ((int) data_get($input, 'profile.total_photos', 0) < 5 || data_get($input, 'profile.main_image_present') === false) {
            $suggestions[] = $this->package($input, [
                'type' => 'photo',
                'priority' => 'high',
                'title' => 'Add current business photos',
                'summary' => 'Plan real photos of the storefront, team, products, rooms, or completed work.',
                'post_title' => 'Fresh photos from '.$this->businessName($input),
                'angle' => 'post fresh photos of the location, team, products, or service experience this week',
                'cta' => 'See what to expect before you visit',
                'posting_date' => now()->addDays(3)->toDateString(),
                'reason' => 'Profile photo signals are low or incomplete.',
                'evidence' => [['source' => 'business_profile', 'detail' => 'Total photos: '.(data_get($input, 'profile.total_photos') ?? 'unknown')]],
            ]);
        }

        foreach ((array) data_get($input, 'profile.missing_profile_fields', []) as $field) {
            $suggestions[] = [
                'type' => 'profile_optimization',
                'priority' => in_array($field, ['website', 'phone', 'address', 'hours'], true) ? 'critical' : 'high',
                'title' => 'Complete missing profile field: '.str($field)->replace('_', ' ')->headline(),
                'summary' => 'Review and complete this Google Business Profile field manually if the value is accurate.',
                'suggested_timing' => 'As soon as verified',
                'reason' => 'Missing profile data can reduce customer confidence and local search quality.',
                'evidence' => [['source' => 'business_profile', 'detail' => 'Missing field: '.$field]],
                'seo_notes' => ['Profile completeness is a foundational local SEO signal.'],
                'compliance_warnings' => ['Verify the field value before updating Google Business Profile manually.'],
            ];
        }

        foreach ((array) data_get($input, 'review_topics.positive_topics', []) as $topic) {
            $suggestions[] = $this->package($input, [
                'type' => 'review_driven_content',
                'priority' => 'high',
                'title' => 'Turn recurring review praise into content: '.$topic,
                'summary' => 'Use real customer praise themes as inspiration for posts or articles without quoting private reviewer details.',
                'post_title' => str($topic)->headline().' at '.$this->businessName($input),
                'angle' => 'explain how the team supports the customer experience people often mention: '.$topic,
                'cta' => 'Contact us to learn more',
                'article' => true,
                'reason' => 'Recurring review topics provide safe, customer-driven content ideas.',
                'evidence' => [['source' => 'review_topics', 'detail' => (string) $topic]],
            ]);
        }

        foreach ((array) data_get($input, 'events', []) as $event) {
            $type = data_get($event, 'source_type') === 'seasonal_calendar' ? 'seasonal_content' : 'local_event_content';
            $eventTitle = (string) data_get($event, 'title');
            $eventDate = data_get($event, 'event_date');

            $suggestions[] = $this->package($input, [
                'type' => $type,
                'priority' => data_get($event, 'source_type') === 'local_event_search' ? 'high' : 'medium',
                'title' => 'Plan content for '.$eventTitle,
                'summary' => data_get($event, 'source_type') === 'seasonal_calendar'
                    ? 'Use this as seasonal inspiration only; do not imply a real event or offer unless approved.'
                    : 'Create locally relevant content only after verifying the event details from the source.',
                'post_title' => $type === 'seasonal_content' ? $eventTitle.' ideas from '.$this->businessName($input) : 'Local note for '.$eventTitle,
                'angle' => $type === 'seasonal_content'
                    ? 'connect useful seasonal advice to the business without inventing an event, discount, or urgency'
                    : 'share a helpful local tip or visit reminder for customers near '.$eventTitle.' without claiming sponsorship',
                'cta' => 'Plan your visit',
                'posting_date' => $eventDate ? Carbon::parse($eventDate)->subDays(7)->toDateString() : now()->addWeek()->toDateString(),
                'article' => $type === 'seasonal_content',
                'reason' => 'Upcoming local or seasonal timing can make profile content more useful.',
                'evidence' => [[
                    'source' => $type === 'seasonal_content' ? 'seasonal_calendar' : 'local_event',
                    'detail' => $eventTitle.($eventDate ? ' on '.$eventDate : ''),
                ]],
                'source_event_title' => $eventTitle,
                'source_event_date' => $eventDate,
                'source_url' => data_get($event, 'source_url'),
                'source_domain' => data_get($event, 'source_domain'),
            ]);
        }

        foreach (['planned_offers' => 'offer', 'planned_events' => 'event', 'planned_services' => 'product_service', 'planned_products' => 'product_service'] as $key => $type) {
            foreach ((array) data_get($input, 'growth_plan.'.$key, []) as $plannedItem) {
                $suggestions[] = $this->package($input, [
                    'type' => $type,
                    'priority' => 'high',
                    'title' => 'Create content for planned '.str($key)->after('planned_')->singular(),
                    'summary' => 'Because this item is in the Growth Plan, it can be treated as planned business context after approval.',
                    'post_title' => str((string) $plannedItem)->headline().' at '.$this->businessName($input),
                    'angle' => 'introduce '.$plannedItem.' with clear availability, accurate details, and no unsupported claims',
                    'cta' => $type === 'offer' ? 'Ask us for details' : 'Contact us to learn more',
                    'posting_date' => now()->addDays(2)->toDateString(),
                    'reason' => 'Growth Plan item: '.$plannedItem,
                    'evidence' => [['source' => 'growth_plan', 'detail' => (string) $plannedItem]],
                ]);
            }
        }

        return $suggestions;
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function package(array $input, array $data): array
    {
        $businessName = $this->businessName($input);
        $city = (string) data_get($input, 'location.city', 'your area');
        $category = $this->category($input);
        $keywords = $this->keywords($input, $data);
        $postTitle = (string) $data['post_title'];
        $angle = (string) $data['angle'];
        $cta = (string) $data['cta'];
        $eventTail = filled($data['source_event_title'] ?? null)
            ? ' We are using '.($data['source_event_title']).' as local context only; please confirm the details before publishing.'
            : '';

        $postText = "{$postTitle}\n\n{$businessName} in {$city} is sharing a quick update for local customers: {$angle}. If this fits your current services and approvals, use this post to help people understand what to expect from your {$category}.\n\n{$cta}.{$eventTail}";

        $postShortText = "{$businessName} in {$city}: {$angle}. {$cta}.";

        // For local_event_content without a date, skip post text so user knows to verify first
        if ($data['type'] === 'local_event_content' && blank($data['source_event_date'] ?? null)) {
            $postText = '';
            $postShortText = '';
        }

        return $data + [
            'suggested_post_title' => $postTitle,
            'suggested_post_text' => $postText,
            'suggested_post_short_text' => $postShortText,
            'suggested_article_text' => ($data['article'] ?? false) ? $this->articleText($businessName, $city, $category, $postTitle, $angle, $cta) : null,
            'suggested_photo_brief' => "Use a real, current photo from {$businessName}: storefront, team, product/service setup, or a customer-facing detail that matches this post.",
            'suggested_alt_text' => "{$businessName} {$category} in {$city} related to {$postTitle}.",
            'suggested_cta' => $cta,
            'suggested_keywords' => $keywords,
            'suggested_local_keywords' => $keywords,
            'suggested_hashtags' => $this->hashtags($keywords),
            'suggested_timing' => 'Post during normal customer planning hours.',
            'suggested_posting_date' => $data['posting_date'] ?? now()->addDay()->toDateString(),
            'suggested_posting_time' => '09:00',
            'seo_score' => 82,
            'seo_notes' => [
                'Uses business name, city, and category naturally.',
                'Keeps the CTA manual and factual.',
                'Avoids invented discounts, sponsorships, and guarantees.',
                $data['type'] === 'seasonal_content' ? 'Uses the seasonal opportunity as content timing, not as a fake event claim.' : 'Uses grounded local SEO context.',
            ],
            'compliance_warnings' => [
                'Confirm all services, offers, event references, and photos are accurate before publishing.',
            ],
        ];
    }

    private function businessName(array $input): string
    {
        return (string) data_get($input, 'location.name', 'the business');
    }

    private function category(array $input): string
    {
        return (string) (data_get($input, 'profile.categories.0') ?: 'local business');
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<int, string>
     */
    private function keywords(array $input, array $data): array
    {
        return collect([
            $this->category($input),
            trim($this->category($input).' '.(string) data_get($input, 'location.city')),
            trim((string) data_get($input, 'location.city').' local business'),
            data_get($data, 'source_event_title'),
        ])
            ->filter()
            ->map(fn (string $keyword): string => Str::of($keyword)->squish()->limit(60, '')->toString())
            ->unique()
            ->take(4)
            ->values()
            ->all();
    }

    /**
     * @param  array<int, string>  $keywords
     * @return array<int, string>
     */
    private function hashtags(array $keywords): array
    {
        return collect($keywords)
            ->take(3)
            ->map(fn (string $keyword): string => '#'.Str::of($keyword)->title()->replaceMatches('/[^A-Za-z0-9]/', '')->limit(30, '')->toString())
            ->filter(fn (string $hashtag): bool => strlen($hashtag) > 3)
            ->values()
            ->all();
    }

    private function articleText(string $businessName, string $city, string $category, string $postTitle, string $angle, string $cta): string
    {
        return "{$postTitle}\n\nCustomers in {$city} often look for clear, practical information before choosing a {$category}. {$businessName} can use this topic to answer common questions, show what makes the experience helpful, and connect the timing to real local needs.\n\nFocus the article on what customers should know, what they can expect, and how to take the next step. {$cta}.";
    }
}
