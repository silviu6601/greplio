<?php

namespace Tests\Feature;

use App\Constants\GreplioAiTask;
use App\Constants\MarketingPostStatus;
use App\Jobs\Greplio\GenerateMarketingBlogPostJob;
use App\Jobs\Greplio\GenerateMarketingSocialPostJob;
use App\Models\BlogPost;
use App\Models\MarketingGenerationRun;
use App\Models\MarketingPost;
use App\Services\Greplio\Marketing\MarketingAutomationPlanner;
use App\Services\Greplio\Marketing\MarketingBlogContentGenerator;
use App\Services\Greplio\Marketing\MarketingImageGenerator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

class MarketingAutomationTest extends MarketingTestCase
{
    public function test_social_automation_disabled_never_generates(): void
    {
        Bus::fake();
        $this->configureAutomation(['social_automation_enabled' => false]);

        $result = app(MarketingAutomationPlanner::class)->plan()['social'];

        $this->assertSame('disabled', $result['status']);
        Bus::assertNotDispatched(GenerateMarketingSocialPostJob::class);
    }

    public function test_social_automation_not_due_does_not_generate(): void
    {
        Bus::fake();
        $this->configureAutomation(['social_automation_enabled' => true, 'social_frequency_days' => 3]);

        $this->marketingPost(['internal_title' => 'Recent post keeps the slot busy']);

        $result = app(MarketingAutomationPlanner::class)->plan()['social'];

        $this->assertSame('not_due', $result['status']);
        Bus::assertNotDispatched(GenerateMarketingSocialPostJob::class);
    }

    public function test_social_automation_due_generates_exactly_one_post(): void
    {
        $this->resetMarketingPosts();
        $this->seedStaleSocialPost();

        $this->configureAutomation(['social_automation_enabled' => true]);

        $this->fakeDeepSeekStructured($this->socialPayload([
            'internal_title' => 'Autonomous run picks the next pillar',
            'variants' => [[
                'platform' => 'LINKEDIN',
                'text' => 'Autonomous run picks the next pillar and drafts it for review.',
                'title' => '',
                'description' => '',
                'first_comment' => '',
            ]],
        ]));

        $before = MarketingPost::query()->count();

        $result = app(MarketingAutomationPlanner::class)->plan()['social'];

        $this->assertSame('dispatched', $result['status']);
        $this->assertSame($before + 1, MarketingPost::query()->count());
        $this->assertDatabaseHas('marketing_posts', [
            'source' => 'automation',
            'status' => MarketingPostStatus::READY->value,
        ]);
    }

    public function test_social_existing_slot_prevents_duplicate_autonomous_posts(): void
    {
        Bus::fake();
        Carbon::setTestNow(Carbon::parse('2026-10-01 11:00:00', 'UTC'));

        try {
            $this->configureAutomation([
                'social_automation_enabled' => true,
                'social_preferred_time' => '10:00',
                'social_frequency_days' => 1,
                'timezone' => 'UTC',
            ]);
            $settings = $this->marketingSettings();

            // A manual post already sits inside the slot window the planner
            // would fill (due = 2026-10-01 10:00, window +/- 24h).
            MarketingPost::query()->create([
                'internal_title' => 'Manually planned post',
                'status' => MarketingPostStatus::SCHEDULED->value,
                'source' => 'manual',
                'target_platforms' => ['LINKEDIN'],
                'scheduled_at' => Carbon::parse('2026-09-30 10:00:00', 'UTC'),
            ]);

            $planner = app(MarketingAutomationPlanner::class);
            $due = $planner->socialDueAt($settings->refresh());

            $this->assertSame('2026-10-01 10:00:00', $due->toDateTimeString());
            $this->assertTrue($planner->slotOccupied($due));

            $result = $planner->plan()['social'];

            $this->assertSame('slot_occupied', $result['status']);
            $this->assertFalse($result['dispatched']);
            Bus::assertNotDispatched(GenerateMarketingSocialPostJob::class);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_planner_lock_prevents_two_simultaneous_slot_runs(): void
    {
        $this->resetMarketingPosts();
        $this->seedStaleSocialPost();
        $this->configureAutomation(['social_automation_enabled' => true]);
        $settings = $this->marketingSettings();

        $due = app(MarketingAutomationPlanner::class)->socialDueAt($settings);
        $lock = Cache::lock('marketing:planner:social:'.$due->format('Y-m-d-H'), 600);
        $this->assertTrue($lock->get());

        try {
            $result = app(MarketingAutomationPlanner::class)->plan()['social'];
            $this->assertSame('locked', $result['status']);
        } finally {
            $lock->release();
        }
    }

    public function test_global_pause_stops_new_social_and_blog_generation(): void
    {
        Bus::fake();

        $this->configureAutomation([
            'social_automation_enabled' => true,
            'blog_automation_enabled' => true,
            'automation_paused' => true,
        ]);

        $plan = app(MarketingAutomationPlanner::class)->plan();

        $this->assertSame('disabled', $plan['social']['status']);
        $this->assertSame('disabled', $plan['blog']['status']);
        Bus::assertNotDispatched(GenerateMarketingSocialPostJob::class);
        Bus::assertNotDispatched(GenerateMarketingBlogPostJob::class);
    }

    public function test_blog_automation_disabled_never_generates(): void
    {
        Bus::fake();

        $this->configureAutomation(['blog_automation_enabled' => false]);

        $result = app(MarketingAutomationPlanner::class)->plan()['blog'];

        $this->assertSame('disabled', $result['status']);
        Bus::assertNotDispatched(GenerateMarketingBlogPostJob::class);
    }

    public function test_blog_automation_due_generates_exactly_one_article(): void
    {
        $this->createAdminUser();

        $this->configureAutomation([
            'blog_automation_enabled' => true,
            'blog_social_promotion' => true,
        ]);

        /*
         * The planner bases the next blog slot on the MOST RECENT published
         * article, so every published article from other tests must be moved
         * into the past for this slot to be genuinely due.
         */
        BlogPost::query()->whereNotNull('published_at')->get()->each(function (BlogPost $post): void {
            $post->forceFill(['published_at' => now()->subDays(3)])->saveQuietly();
        });

        $this->fakeDeepSeekStructured($this->blogPayload());

        $before = BlogPost::query()->count();

        $result = app(MarketingAutomationPlanner::class)->plan()['blog'];

        $this->assertSame('dispatched', $result['status']);
        $this->assertSame($before + 1, BlogPost::query()->count());

        $article = BlogPost::query()->orderByDesc('id')->first();
        $this->assertFalse((bool) $article->is_published);
    }

    public function test_blog_publish_creates_at_most_one_social_promotion(): void
    {
        $admin = $this->createAdminUser();
        $this->configureAutomation(['blog_social_promotion' => true]);

        $blogPost = BlogPost::withoutEvents(fn (): BlogPost => BlogPost::create([
            'user_id' => $admin->id,
            'author_id' => $admin->id,
            'title' => 'How multi-location teams spot customer problems earlier',
            'slug' => 'multi-location-customer-problems-'.uniqid(),
            'description' => 'A practical look at spotting recurring problems earlier.',
            'body' => '<p>Educational body.</p>',
            'is_published' => true,
            'published_at' => now(),
        ]));

        $generator = app(MarketingBlogContentGenerator::class);

        $first = $generator->promote($blogPost);
        $second = $generator->promote($blogPost);

        $this->assertNotNull($first);
        $this->assertSame($first->getKey(), $second?->getKey());
        $this->assertSame(1, MarketingPost::query()->where('source_blog_post_id', $blogPost->getKey())->count());
        $this->assertSame('blog_post', $first->source);
    }

    public function test_image_generation_limit_is_enforced_without_provider_calls(): void
    {
        config()->set('services.greplio.marketing.daily_limits.image', 0);
        Http::fake();

        $post = $this->marketingPost();
        $result = app(MarketingImageGenerator::class)->generate($post, 'Teams reviewing feedback');

        $this->assertFalse($result['ok']);
        $this->assertSame('daily_image_limit_reached', $result['error']);
        Http::assertNothingSent();
    }

    public function test_daily_ai_limit_enforced_by_the_automation_engine(): void
    {
        $this->resetMarketingPosts();
        $this->seedStaleSocialPost();

        $this->configureAutomation(['social_automation_enabled' => true]);

        foreach (range(1, 5) as $index) {
            MarketingGenerationRun::query()->create([
                'task' => GreplioAiTask::MARKETING_SOCIAL,
                'status' => 'succeeded',
            ]);
        }

        Http::fake();

        $before = MarketingPost::query()->count();

        app(MarketingAutomationPlanner::class)->plan();

        $this->assertSame($before + 1, MarketingPost::query()->count());
        $this->assertSame(
            MarketingPostStatus::NEEDS_ATTENTION->value,
            MarketingPost::query()->orderByDesc('id')->first()->status,
        );
        Http::assertNothingSent();
    }

    /**
     * Test isolation helper: marketing tables are global, so automation tests
     * start from a known marketing history.
     */
    /**
     * Put the marketing settings into a known, explicit baseline for each
     * automation test (the settings row is a global singleton).
     *
     * @param  array<string, mixed>  $overrides
     */
    private function configureAutomation(array $overrides = []): void
    {
        $this->marketingSettings()->forceFill(array_merge([
            'automation_paused' => false,
            'social_automation_enabled' => false,
            'blog_automation_enabled' => false,
            'social_frequency_days' => 1,
            'blog_frequency_days' => 1,
            'social_approval_mode' => 'draft_for_review',
            'blog_approval_mode' => 'draft_for_review',
            'social_image_generation' => false,
            'blog_cover_image' => false,
        ], $overrides))->save();
    }

    private function resetMarketingPosts(): void
    {
        MarketingPost::query()->get()->each->delete();
    }

    /**
     * A post older than the configured frequency, so the next slot is due.
     */
    private function seedStaleSocialPost(): void
    {
        $post = MarketingPost::query()->create([
            'internal_title' => 'Historical marketing post',
            'status' => MarketingPostStatus::PUBLISHED->value,
            'source' => 'manual',
            'target_platforms' => ['LINKEDIN'],
            'published_at' => now()->subDays(3),
        ]);

        $post->forceFill([
            'created_at' => now()->subDays(3),
            'updated_at' => now()->subDays(3),
        ])->saveQuietly();
    }

    /**
     * @return array<string, mixed>
     */
    private function blogPayload(): array
    {
        return [
            'title' => 'How multi-location businesses monitor Google reviews without drowning in notifications',
            'slug' => 'monitor-google-reviews-without-notifications',
            'excerpt' => 'A practical approach to review monitoring across many locations.',
            'body' => '<h2>Start with the pattern</h2><p>'.str_repeat('Review monitoring should surface the recurring problems instead of every individual notification. ', 12).'</p>',
            'seo_title' => 'Monitoring Google reviews across locations',
            'meta_description' => 'How multi-location teams monitor Google reviews without notification overload.',
            'category' => 'Reputation Management',
            'tags' => ['reviews', 'multi-location'],
            'cover_image_concept' => 'Operations team reviewing feedback across locations',
            'social_summary' => 'Review monitoring should surface patterns, not noise.',
            'cta' => 'See how Greplio works',
        ];
    }
}
