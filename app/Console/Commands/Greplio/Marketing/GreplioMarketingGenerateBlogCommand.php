<?php

namespace App\Console\Commands\Greplio\Marketing;

use App\Models\MarketingContentPillar;
use App\Models\MarketingSetting;
use App\Services\Greplio\Marketing\MarketingBlogContentGenerator;
use Illuminate\Console\Command;

class GreplioMarketingGenerateBlogCommand extends Command
{
    protected $signature = 'greplio:marketing:generate-blog
        {--pillar= : Content pillar key}
        {--publish : Publish immediately instead of saving a draft}';

    protected $description = 'Generate one Greplio blog article through the existing SaaSykit Blog';

    public function handle(MarketingBlogContentGenerator $generator): int
    {
        $settings = MarketingSetting::current();
        $pillar = MarketingContentPillar::query()->where('key', (string) $this->option('pillar'))->first()
            ?? MarketingContentPillar::query()->enabled()->orderBy('sort')->first();

        $result = $generator->generate([
            'pillar_key' => $pillar?->key,
            'approval_mode' => $this->option('publish') ? 'auto_publish' : 'draft_for_review',
            'generate_cover_image' => false,
        ]);

        if (! $result['ok'] || $result['blog_post'] === null) {
            $this->error('Generation failed: '.$result['error']);

            return self::FAILURE;
        }

        $this->info('Generated blog post #'.$result['blog_post']->getKey().' ('.$result['blog_post']->title.').');

        return self::SUCCESS;
    }
}
