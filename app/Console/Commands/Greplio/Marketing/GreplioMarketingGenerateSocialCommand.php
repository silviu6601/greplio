<?php

namespace App\Console\Commands\Greplio\Marketing;

use App\Constants\MarketingPostStatus;
use App\Models\MarketingContentPillar;
use App\Models\MarketingPost;
use App\Models\MarketingSetting;
use App\Services\Greplio\Marketing\MarketingSocialContentGenerator;
use Illuminate\Console\Command;

class GreplioMarketingGenerateSocialCommand extends Command
{
    protected $signature = 'greplio:marketing:generate-social
        {--pillar= : Content pillar key}
        {--type=educational : Content type}
        {--topic= : Optional topic hint}';

    protected $description = 'Generate one Greplio marketing social post draft';

    public function handle(MarketingSocialContentGenerator $generator): int
    {
        $settings = MarketingSetting::current();
        $pillar = MarketingContentPillar::query()->where('key', (string) $this->option('pillar'))->first()
            ?? MarketingContentPillar::query()->enabled()->orderBy('sort')->first();

        $post = MarketingPost::query()->create([
            'internal_title' => (string) ($this->option('topic') ?: 'Marketing draft '.now()->toDateString()),
            'topic' => (string) $this->option('topic') ?: $pillar?->name,
            'content_pillar_id' => $pillar?->getKey(),
            'content_type' => (string) $this->option('type'),
            'status' => MarketingPostStatus::DRAFT->value,
            'source' => 'ai',
            'target_platforms' => $settings->enabledPlatforms(),
        ]);

        $result = $generator->generate($post, ['pillar_key' => $pillar?->key]);

        if (! $result['ok']) {
            $this->error('Generation failed: '.$result['error']);

            return self::FAILURE;
        }

        $this->info('Generated marketing post '.$post->uuid.' (status: '.$post->refresh()->status.').');

        return self::SUCCESS;
    }
}
