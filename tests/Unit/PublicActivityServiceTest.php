<?php

namespace Tests\Unit;

use App\Services\Prospects\PublicActivityService;
use Tests\TestCase;

class PublicActivityServiceTest extends TestCase
{
    public function test_reviews_derive_activity_and_observed_owner_replies_deterministically(): void
    {
        $service = app(PublicActivityService::class);
        $result = $service->reviews([
            [
                'review_text' => 'Friendly and fast service.',
                'profile_name' => 'Sam',
                'rating' => ['value' => 5],
                'timestamp' => now()->subDays(2)->toIso8601String(),
                'owner_answer' => 'Thank you, Sam!',
                'owner_timestamp' => now()->subDays(1)->toIso8601String(),
            ],
            [
                'review_text' => 'Could be better.',
                'profile_name' => 'Alex',
                'rating' => ['value' => 3],
                'timestamp' => now()->subDays(10)->toIso8601String(),
                'owner_answer' => '',
            ],
            ['review_text' => ''],
        ]);

        $this->assertTrue($result['observed']);
        $this->assertSame(2, $result['sampled_count']);
        $this->assertSame(1, $result['observed_owner_replies']);
        $this->assertSame(50, $result['reply_rate_percent']);
        $this->assertSame(1, $result['unanswered_count']);
        $this->assertCount(2, $result['recent']);
        $this->assertTrue($result['recent'][0]['has_owner_reply']);
    }

    public function test_posts_ignore_rows_without_any_public_content(): void
    {
        $service = app(PublicActivityService::class);
        $result = $service->posts([
            [
                'type' => 'google_business_post',
                'post_text' => 'New seasonal offer is here.',
                'post_date' => '2 days ago',
                'timestamp' => now()->subDays(2)->toIso8601String(),
                'url' => 'https://posts.google.com/example',
                'images' => ['image.jpg'],
            ],
            ['type' => 'google_business_post'],
        ]);

        $this->assertTrue($result['observed']);
        $this->assertSame(1, $result['sampled_count']);
        $this->assertSame(2, $result['latest_post_age_days']);
        $this->assertCount(1, $result['recent']);
        $this->assertTrue($result['recent'][0]['has_image']);
    }
}
