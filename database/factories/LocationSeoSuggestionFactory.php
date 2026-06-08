<?php

namespace Database\Factories;

use App\Models\Location;
use App\Models\LocationSeoSuggestion;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<LocationSeoSuggestion>
 */
class LocationSeoSuggestionFactory extends Factory
{
    public function definition(): array
    {
        return [
            'location_id' => Location::factory(),
            'suggestion_type' => 'google_post',
            'priority' => 'medium',
            'status' => 'suggested',
            'title' => fake()->sentence(4),
            'summary' => fake()->sentence(12),
            'suggested_post_title' => 'This Week at '.fake()->company(),
            'suggested_post_text' => fake()->paragraph(),
            'suggested_post_short_text' => fake()->sentence(14),
            'suggested_article_text' => fake()->paragraphs(3, true),
            'suggested_photo_brief' => null,
            'suggested_alt_text' => 'Business photo for local customers.',
            'suggested_article_outline' => ['Intro', 'Local angle'],
            'suggested_keywords' => ['local'],
            'suggested_hashtags' => ['#LocalBusiness'],
            'suggested_local_keywords' => ['local service'],
            'suggested_cta' => 'Learn more',
            'suggested_timing' => 'This week',
            'suggested_posting_date' => now()->addDay()->toDateString(),
            'suggested_posting_time' => '09:00',
            'seo_score' => 82,
            'seo_notes' => ['Uses local and business terms naturally.'],
            'compliance_warnings' => [],
            'reason' => 'Recent cadence opportunity.',
            'evidence' => [['source' => 'post_cadence', 'detail' => 'No recent post']],
            'ai_provider' => 'rule_based',
            'prompt_version' => 'v1',
            'input_hash' => hash('sha256', fake()->uuid()),
            'generated_at' => now(),
            'metadata' => ['disclaimer' => 'Suggestions only. Confirm accuracy before publishing. Greplio does not post to Google automatically.'],
        ];
    }
}
