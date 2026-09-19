<?php

namespace Database\Factories;

use App\Models\ContentIdea;
use App\Models\Location;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ContentIdea>
 */
class ContentIdeaFactory extends Factory
{
    protected $model = ContentIdea::class;

    public function definition(): array
    {
        return [
            'tenant_id' => fn (array $attributes) => Location::query()->whereKey($attributes['location_id'])->value('tenant_id'),
            'location_id' => Location::factory(),
            'idea_key' => 'whats_new',
            'status' => ContentIdea::STATUS_POST_NEXT,
            'freshness' => ContentIdea::FRESHNESS_EVERGREEN,
            'title' => 'Show what a first visit looks like',
            'why_now' => 'New customers are finding you on Google and want to know what to expect.',
            'content_angle' => 'Walk a first-time customer through the experience, step by step.',
            'key_points' => [
                'What happens when a customer arrives',
                'What makes the visit easy and comfortable',
                'What customers mention most often',
            ],
            'suggested_visual' => 'A bright, welcoming photo of the space during normal business hours.',
            'evidence_basis' => [
                ['label' => 'Business profile', 'detail' => 'Business category and description'],
            ],
            'prompt_version' => 'content-opportunity:v1',
            'first_seen_at' => now()->subDay(),
            'last_refreshed_at' => now(),
        ];
    }

    public function forLocation(Location $location, string $ideaKey = 'whats_new'): static
    {
        return $this->state(fn (): array => [
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'idea_key' => $ideaKey,
        ]);
    }
}
