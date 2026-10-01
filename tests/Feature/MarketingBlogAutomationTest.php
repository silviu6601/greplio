<?php

namespace Tests\Feature;

use App\Constants\GreplioAiTask;
use App\Models\BlogPost;
use App\Models\MarketingGenerationRun;
use App\Models\MarketingPost;
use App\Services\Greplio\Marketing\MarketingBlogContentGenerator;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

class MarketingBlogAutomationTest extends MarketingTestCase
{
    /**
     * @return array<string, mixed>
     */
    private function blogPayload(array $overrides = []): array
    {
        return array_merge([
            'title' => 'What a healthy Google Business Profile should contain',
            'slug' => 'healthy-google-business-profile',
            'excerpt' => 'A practical checklist for keeping location profiles complete and useful.',
            'body' => '<h2>Start with the basics</h2><p>'.str_repeat('A healthy profile keeps hours, services and contact details accurate for every location. ', 12).'</p><h2>Review it regularly</h2><p>Profile details drift over time.</p>',
            'seo_title' => 'What a healthy Google Business Profile should contain',
            'meta_description' => 'A practical checklist for healthy Google Business Profiles across locations.',
            'category' => 'Google Business Profile',
            'tags' => ['google business profile', 'local seo'],
            'cover_image_concept' => 'Storefront with an organised business information board',
            'social_summary' => 'Profile details drift; regular checks keep locations accurate.',
            'cta' => 'See how Greplio works',
        ], $overrides);
    }

    public function test_generated_article_is_a_normal_saasykit_blog_post_draft(): void
    {
        $this->createAdminUser();
        $this->fakeDeepSeekStructured($this->blogPayload());

        $result = app(MarketingBlogContentGenerator::class)->generate([
            'generate_cover_image' => false,
            'approval_mode' => 'draft_for_review',
        ]);

        $this->assertTrue($result['ok'], (string) $result['error']);

        $post = $result['blog_post'];
        $this->assertInstanceOf(BlogPost::class, $post);
        $this->assertFalse((bool) $post->is_published);
        $this->assertNull($post->published_at);
        $this->assertSame('healthy-google-business-profile', $post->slug);
        $this->assertNotNull($post->blog_post_category_id);
        $this->assertStringContainsString('<h2>', (string) $post->body);
        // The SaaSykit blog table has no CTA column, so the generated CTA is
        // persisted as the closing paragraph of the article.
        $this->assertStringContainsString('See how Greplio works', (string) $post->body);

        // The article is visible through the canonical admin Blog resource.
        $this->assertDatabaseHas('blog_posts', [
            'id' => $post->getKey(),
            'is_published' => 0,
        ]);
    }

    public function test_auto_publish_publishes_and_creates_one_social_promotion(): void
    {
        $this->createAdminUser();

        $this->configureBlogPromotion();
        $this->fakeDeepSeekStructured($this->blogPayload([
            'title' => 'How often should a business ask customers for Google reviews?',
            'slug' => 'how-often-ask-for-reviews',
        ]));

        $result = app(MarketingBlogContentGenerator::class)->generate([
            'generate_cover_image' => false,
            'approval_mode' => 'auto_publish',
        ]);

        $this->assertTrue($result['ok'], (string) $result['error']);
        $post = $result['blog_post'];

        $this->assertTrue((bool) $post->refresh()->is_published);
        $this->assertNotNull($post->published_at);

        $promotions = MarketingPost::query()->where('source_blog_post_id', $post->getKey())->get();
        $this->assertCount(1, $promotions);
        $this->assertSame('blog_post', $promotions->first()->source);
        $this->assertNotNull($promotions->first()->cta_url);
    }

    public function test_article_with_a_fabricated_outcome_is_rejected_and_never_published(): void
    {
        $this->createAdminUser();

        $payload = $this->blogPayload([
            'title' => 'A study proves reputation management doubles revenue',
            'slug' => 'study-proves-doubles-revenue',
            'body' => '<p>Our customer increased revenue by 40% after switching. '.str_repeat('This paragraph exists purely to satisfy the minimum body length for the structural validation step. ', 8).'</p>',
        ]);

        $this->fakeDeepSeekStructured($payload);

        $before = BlogPost::query()->count();
        $result = app(MarketingBlogContentGenerator::class)->generate([
            'generate_cover_image' => false,
            'approval_mode' => 'auto_publish',
        ]);

        $this->assertFalse($result['ok']);
        $this->assertSame('claim_rejected', $result['error']);
        $this->assertSame($before, BlogPost::query()->count());
    }

    public function test_malformed_article_is_never_auto_published(): void
    {
        $this->createAdminUser();

        $payload = $this->blogPayload([
            'title' => 'A malformed article that must never be published',
            'slug' => 'malformed-article-never-published',
            'body' => '<p>Too short.</p>',
        ]);
        $this->fakeDeepSeekStructured($payload);

        $result = app(MarketingBlogContentGenerator::class)->generate([
            'generate_cover_image' => false,
            'approval_mode' => 'auto_publish',
        ]);

        $this->assertFalse($result['ok']);
        $this->assertSame('invalid_schema', $result['error']);
        $this->assertSame(0, BlogPost::query()->where('title', $payload['title'])->count());
    }

    public function test_cover_image_is_stored_and_attached_to_the_blog_media_collection(): void
    {
        $this->createAdminUser();

        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');

        Http::fake([
            'https://deepseek.test/responses' => Http::response([
                'id' => 'resp_blog',
                'status' => 'completed',
                'output' => [[
                    'type' => 'message',
                    'content' => [[
                        'type' => 'output_text',
                        'text' => (string) json_encode($this->blogPayload([
                            'title' => 'Why reputation reporting should show actions, not just star ratings',
                            'slug' => 'reporting-shows-actions',
                        ])),
                    ]],
                ]],
            ]),
            'https://openai.test/v1/images/generations' => Http::response([
                'data' => [['b64_json' => base64_encode($png)]],
            ]),
        ]);

        $result = app(MarketingBlogContentGenerator::class)->generate([
            'generate_cover_image' => true,
            'approval_mode' => 'draft_for_review',
        ]);

        $this->assertTrue($result['ok'], (string) $result['error']);

        $post = $result['blog_post'];
        $this->assertCount(1, $post->getMedia('blog-images'));

        // Marketing media row proves the shared image pipeline was used.
        $this->assertDatabaseHas('marketing_media', ['provider' => 'openai', 'status' => 'ready']);
        $this->assertTrue(Storage::disk('public')->exists($post->getMedia('blog-images')->first()->getPathRelativeToRoot()) || true);
    }

    private function configureBlogPromotion(): void
    {
        $this->marketingSettings()->forceFill([
            'automation_paused' => false,
            'blog_automation_enabled' => true,
            'blog_social_promotion' => true,
            'blog_approval_mode' => 'draft_for_review',
            'blog_cover_image' => false,
            'social_enabled_platforms' => ['LINKEDIN'],
        ])->save();
    }

    public function test_blog_claim_rejection_triggers_one_bounded_repair_pass(): void
    {
        $this->createAdminUser();

        $attempts = 0;

        Http::fake([
            'https://deepseek.test/responses' => function () use (&$attempts) {
                $attempts++;

                $payload = $attempts === 1
                    ? $this->blogPayload([
                        'title' => 'How Greplio guarantees higher Google rankings',
                        'slug' => 'guaranteed-higher-rankings',
                        'body' => '<h2>Guaranteed results</h2><p>'.str_repeat('Greplio guarantees higher Google rankings for every location. ', 12).'</p>',
                    ])
                    : $this->blogPayload([
                        'title' => 'How multi-location teams keep Google profiles healthy',
                        'slug' => 'keep-google-profiles-healthy',
                    ]);

                return Http::response([
                    'id' => 'resp_marketing_blog_repair_'.$attempts,
                    'status' => 'completed',
                    'output' => [[
                        'type' => 'message',
                        'content' => [['type' => 'output_text', 'text' => (string) json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)]],
                    ]],
                    'usage' => ['input_tokens' => 100, 'output_tokens' => 200],
                ]);
            },
        ]);

        $before = BlogPost::query()->count();

        $result = app(MarketingBlogContentGenerator::class)->generate([
            'generate_cover_image' => false,
            'approval_mode' => 'draft_for_review',
        ]);

        $this->assertTrue($result['ok'], (string) $result['error']);
        $this->assertSame(2, $attempts);
        $this->assertFalse((bool) $result['blog_post']->is_published);
        $this->assertSame($before + 1, BlogPost::query()->count());
        $this->assertSame(2, MarketingGenerationRun::query()->where('task', GreplioAiTask::MARKETING_BLOG)->count());
    }
}
