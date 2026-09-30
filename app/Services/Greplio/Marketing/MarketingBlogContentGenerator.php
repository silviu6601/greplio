<?php

namespace App\Services\Greplio\Marketing;

use App\Constants\GreplioAiTask;
use App\Constants\MarketingApprovalMode;
use App\Events\SitemapChanged;
use App\Models\BlogPost;
use App\Models\BlogPostCategory;
use App\Models\MarketingContentPillar;
use App\Models\MarketingGenerationRun;
use App\Models\MarketingPost;
use App\Models\MarketingSetting;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Generates durable Greplio blog articles into the EXISTING SaaSykit BlogPost
 * model. There is deliberately no parallel marketing blog table.
 */
class MarketingBlogContentGenerator
{
    public const CATEGORIES = [
        'Google Reviews',
        'Reputation Management',
        'Customer Experience',
        'Review Responses',
        'Review Growth',
        'Google Business Profile',
        'Local SEO',
        'Local Visibility',
        'Multi-location Management',
        'Google Posts',
        'Business Operations',
        'Reputation Reporting',
    ];

    public function __construct(
        private readonly MarketingAiGateway $gateway,
        private readonly MarketingReferenceData $reference,
        private readonly MarketingAntiRepetitionService $antiRepetition,
        private readonly MarketingClaimValidator $claimValidator,
        private readonly MarketingCostGuard $costGuard,
        private readonly MarketingImageGenerator $imageGenerator,
    ) {}

    /**
     * @param  array<string, mixed>  $options
     * @return array{ok: bool, blog_post: ?BlogPost, error: ?string, violations: array<int, string>}
     */
    public function generate(array $options = []): array
    {
        if (! $this->costGuard->allow(GreplioAiTask::MARKETING_BLOG)) {
            return $this->failure('daily_limit_reached', ['daily_limit_reached']);
        }

        $pillarKey = (string) ($options['pillar_key'] ?? '');
        $packet = $this->reference->packet($pillarKey);

        $response = $this->gateway->generate(
            GreplioAiTask::MARKETING_BLOG,
            [
                'messages' => [
                    ['role' => 'system', 'content' => self::systemPrompt()],
                    ['role' => 'user', 'content' => (string) json_encode($this->promptPayload($packet, $options), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)],
                ],
            ],
            [
                'structured' => true,
                'schema_name' => 'greplio_marketing_blog',
                'schema' => self::responseSchema(),
                'max_output_tokens' => (int) config('services.greplio.ai_manager.tasks.marketing_blog.max_output_tokens', 12000),
            ],
        );

        if (! $response['ok'] || $response['result'] === null) {
            return $this->failure('provider_'.($response['category'] ?? 'unknown'));
        }

        $result = $response['result'];
        $structured = is_array($result->structured) ? $result->structured : $this->decode($result->content);

        if ($structured === null) {
            return $this->failure('invalid_schema');
        }

        $errors = $this->validateStructure($structured);

        if ($errors !== []) {
            return $this->failure('invalid_schema', $errors);
        }

        $claimResult = $this->claimValidator->validate(
            (string) $structured['title']."\n".(string) $structured['excerpt']."\n".strip_tags((string) $structured['body']),
        );

        if (! $claimResult['ok']) {
            Log::warning('greplio.marketing.blog_claim_rejected', ['rules' => $claimResult['hard_failures']]);

            return $this->failure('claim_rejected', $claimResult['hard_failures']);
        }

        $repetition = $this->antiRepetition->check(
            (string) $structured['title'],
            array_merge($packet['recent']['blog_titles'], $packet['recent']['titles']),
        );

        if ($repetition['duplicate']) {
            return $this->failure('duplicate_topic', ['duplicate_topic']);
        }

        $approvalMode = MarketingApprovalMode::tryFrom((string) ($options['approval_mode'] ?? $packet['settings']->blog_approval_mode))
            ?? MarketingApprovalMode::DRAFT_FOR_REVIEW;
        $publish = $approvalMode === MarketingApprovalMode::AUTO_PUBLISH;

        $blogPost = $this->createBlogPost($structured, $publish, $pillarKey, $result->provider, $result->model, $result->inputTokens, $result->outputTokens);

        if (($options['generate_cover_image'] ?? $packet['settings']->blog_cover_image) && $blogPost !== null) {
            $this->generateCover($blogPost, $structured);
        }

        return ['ok' => true, 'blog_post' => $blogPost, 'error' => null, 'violations' => []];
    }

    /**
     * @param  array<string, mixed>  $structured
     */
    private function createBlogPost(
        array $structured,
        bool $publish,
        string $pillarKey,
        string $provider,
        string $model,
        ?int $inputTokens,
        ?int $outputTokens,
    ): BlogPost {
        $category = $this->resolveCategory((string) ($structured['category'] ?? ''));

        $blogPost = BlogPost::withoutEvents(static fn (): BlogPost => BlogPost::create([
            /*
             * The existing BlogPost creation hook assigns user_id from the
             * authenticated user. Automation runs in a queue with no auth
             * context, so the platform attribution is set explicitly and the
             * hook is bypassed instead of faking a login.
             */
            'user_id' => self::attributionUserId(),
            'author_id' => self::attributionUserId(),
            'title' => Str::limit((string) $structured['title'], 255, ''),
            'slug' => (string) $structured['slug'],
            'description' => Str::limit((string) $structured['excerpt'], 1000, ''),
            'body' => (string) $structured['body'],
            'is_published' => $publish,
            'published_at' => $publish ? now() : null,
            'blog_post_category_id' => $category?->getKey(),
        ]));

        $blogPost->forceFill(['slug' => $this->uniqueSlug((string) $structured['slug'], $blogPost->getKey())])->save();

        $this->linkLatestGenerationRun($blogPost, $provider, $model, $inputTokens, $outputTokens);

        if ($publish) {
            SitemapChanged::dispatch();
            $this->promote($blogPost, $pillarKey);
        }

        return $blogPost;
    }

    /**
     * Greplio corporate marketing is platform-owned: articles are attributed
     * to the first platform admin, never to a tenant user.
     */
    public static function attributionUserId(): ?int
    {
        return User::query()->admin()->orderBy('id')->value('id')
            ?? User::query()->orderBy('id')->value('id');
    }

    private function linkLatestGenerationRun(BlogPost $blogPost, string $provider, string $model, ?int $inputTokens, ?int $outputTokens): void
    {
        $run = MarketingGenerationRun::query()
            ->whereNull('blog_post_id')
            ->whereNull('marketing_post_id')
            ->latest('id')
            ->first();

        if ($run === null) {
            return;
        }

        $run->forceFill([
            'blog_post_id' => $blogPost->getKey(),
            'provider' => $provider,
            'model' => $model,
            'input_tokens' => $inputTokens,
            'output_tokens' => $outputTokens,
        ])->save();
    }

    /**
     * Blog-to-social promotion: at most one MarketingPost per published article.
     */
    public function promote(BlogPost $blogPost, ?string $pillarKey = null): ?MarketingPost
    {
        $settings = MarketingSetting::current();

        if (! $settings->blog_social_promotion) {
            return null;
        }

        $existing = MarketingPost::query()
            ->where('source', 'blog_post')
            ->where('source_blog_post_id', $blogPost->getKey())
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        $pillar = MarketingContentPillar::query()->where('key', $pillarKey ?: 'blog_promotion')->first();

        return MarketingPost::query()->create([
            'internal_title' => 'Promote: '.Str::limit((string) $blogPost->title, 120, ''),
            'topic' => (string) $blogPost->title,
            'content_pillar_id' => $pillar?->getKey(),
            'content_type' => 'blog_promotion',
            'status' => 'draft',
            'source' => 'blog_post',
            'source_blog_post_id' => $blogPost->getKey(),
            'target_platforms' => $settings->enabledPlatforms(),
            'core_copy' => (string) ($blogPost->description ?: ''),
            'cta_text' => $settings->primary_cta,
            'cta_url' => $this->blogUrl($blogPost),
            'prompt_snapshot' => [
                'blog_title' => (string) $blogPost->title,
                'blog_excerpt' => (string) $blogPost->description,
                'admin_idea' => 'Promote this published Greplio article with a genuine insight, not a "new blog post" announcement.',
            ],
        ]);
    }

    public function blogUrl(BlogPost $blogPost): ?string
    {
        try {
            return route('blog.view', ['slug' => $blogPost->slug]);
        } catch (Throwable) {
            return MarketingSetting::current()->website_url;
        }
    }

    private function resolveCategory(string $name): ?BlogPostCategory
    {
        $name = trim($name);

        if ($name === '' || ! in_array($name, self::CATEGORIES, true)) {
            $name = 'Reputation Management';
        }

        return BlogPostCategory::query()->firstOrCreate(
            ['slug' => Str::slug($name)],
            ['name' => $name],
        );
    }

    private function uniqueSlug(string $title, ?int $ignoreId = null): string
    {
        $base = Str::slug($title) ?: 'greplio-article';
        $slug = $base;
        $suffix = 2;

        while (BlogPost::query()->where('slug', $slug)->when($ignoreId, static fn ($query) => $query->whereKeyNot($ignoreId))->exists()) {
            $slug = $base.'-'.$suffix;
            $suffix++;
        }

        return $slug;
    }

    /**
     * @param  array<string, mixed>  $structured
     */
    private function generateCover(BlogPost $blogPost, array $structured): void
    {
        $concept = (string) ($structured['cover_image_concept'] ?? '');

        if ($concept === '') {
            return;
        }

        $result = $this->imageGenerator->generate(new MarketingPost([
            'internal_title' => (string) $structured['title'],
            'topic' => $concept,
        ]), $concept, (string) ($structured['excerpt'] ?? ''));

        if (! $result['ok'] || $result['media'] === null) {
            return;
        }

        try {
            $blogPost->addMedia($result['media']->absolutePath())
                ->usingFileName(Str::uuid().'.png')
                ->toMediaCollection('blog-images');
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /**
     * @param  array<string, mixed>  $packet
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    private function promptPayload(array $packet, array $options): array
    {
        $settings = $packet['settings'];

        return [
            'brand' => [
                'name' => $settings->brand_name,
                'website' => $settings->website_url,
                'positioning' => $settings->positioning,
                'promise' => $settings->promise,
                'primary_cta' => $settings->primary_cta,
                'primary_cta_url' => $settings->primary_cta_url,
                'audience' => $settings->audience,
                'tone' => $settings->tone,
            ],
            'approved_product_facts' => $packet['facts'],
            'forbidden_claims' => $packet['forbidden'],
            'content_pillars' => $packet['pillars'],
            'requested_pillar' => $packet['requested_pillar'],
            'categories' => self::CATEGORIES,
            'topic_hint' => $options['topic'] ?? null,
            'recent_blog_titles' => $packet['recent']['blog_titles'],
            'recent_social_topics' => $packet['recent']['topics'],
            'target_length_words' => 900,
        ];
    }

    /**
     * @param  array<string, mixed>  $structured
     * @return array<int, string>
     */
    private function validateStructure(array $structured): array
    {
        $errors = [];

        foreach (['title', 'slug', 'excerpt', 'body', 'seo_title', 'meta_description', 'category', 'tags', 'cover_image_concept', 'social_summary', 'cta'] as $key) {
            if (! array_key_exists($key, $structured)) {
                $errors[] = 'missing:'.$key;
            }
        }

        if (mb_strlen(trim(strip_tags((string) ($structured['body'] ?? '')))) < 400) {
            $errors[] = 'body_too_short';
        }

        return $errors;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function decode(string $content): ?array
    {
        $decoded = json_decode($content, true);

        if (is_array($decoded)) {
            return $decoded;
        }

        if (preg_match('/\{.*\}/s', $content, $matches) === 1) {
            $decoded = json_decode($matches[0], true);

            if (is_array($decoded)) {
                return $decoded;
            }
        }

        return null;
    }

    /**
     * @param  array<int, string>  $violations
     * @return array{ok: bool, blog_post: null, error: string, violations: array<int, string>}
     */
    private function failure(string $error, array $violations = []): array
    {
        return ['ok' => false, 'blog_post' => null, 'error' => $error, 'violations' => array_values($violations)];
    }

    public static function systemPrompt(): string
    {
        return implode("\n", [
            'You write durable, genuinely useful articles for the Greplio blog.',
            'Greplio is an AI Google reputation and growth manager for multi-location businesses.',
            'Target roughly 80% practical education and 20% Greplio relevance. Do not repeat "Greplio can..." in every paragraph.',
            'Answer a real business question, use useful headings, practical examples and end with one relevant CTA.',
            'Never invent studies, statistics, legal conclusions, customer outcomes, rankings, review growth, revenue results or savings.',
            'Only use the approved product facts supplied. Never imply Greplio publishes review replies automatically.',
            "Never imply Greplio connects Facebook, Instagram, TikTok, YouTube or Snapchat for customers; Greplio's customer social scope is Google Business Profile.",
            'Body must be semantic HTML using <p>, <h2>, <h3>, <ul>/<li> only. No inline styles, no invented sources.',
            'Return one JSON object that matches the supplied schema exactly.',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public static function responseSchema(): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['title', 'slug', 'excerpt', 'body', 'seo_title', 'meta_description', 'category', 'tags', 'cover_image_concept', 'social_summary', 'cta'],
            'properties' => [
                'title' => ['type' => 'string'],
                'slug' => ['type' => 'string'],
                'excerpt' => ['type' => 'string'],
                'body' => ['type' => 'string'],
                'seo_title' => ['type' => 'string'],
                'meta_description' => ['type' => 'string'],
                'category' => ['type' => 'string', 'enum' => self::CATEGORIES],
                'tags' => ['type' => 'array', 'items' => ['type' => 'string']],
                'cover_image_concept' => ['type' => 'string'],
                'social_summary' => ['type' => 'string'],
                'cta' => ['type' => 'string'],
            ],
        ];
    }
}
