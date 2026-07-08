<?php

namespace App\Console\Commands;

use App\Services\Greplio\GoogleReviewPolicySourceService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('greplio:refresh-google-review-policy-sources {--dry-run} {--force}')]
#[Description('Refresh bundled Google review policy source metadata when official-source refresh is enabled.')]
class GreplioRefreshGoogleReviewPolicySourcesCommand extends Command
{
    public function handle(GoogleReviewPolicySourceService $policySourceService): int
    {
        $result = $policySourceService->refreshOfficialSources((bool) $this->option('dry-run'), (bool) $this->option('force'));

        $this->line('refresh_enabled: '.($policySourceService->refreshEnabled() ? 'yes' : 'no'));
        $this->line('dry_run: '.($result['dry_run'] ? 'yes' : 'no'));
        $this->line('refresh_skipped: '.($result['skipped'] ? 'yes' : 'no'));
        $this->line('sources_configured: '.count($result['sources']));
        $this->line('sources_refreshed: '.$result['refreshed']);
        $this->line('sources_failed: '.$result['failed']);
        $this->line('policy_hash: '.$result['policy_hash']);
        $this->line('policy_source_status: '.$result['source_status']);
        $this->line('categories_found: '.count($policySourceService->safePolicySummaries()));

        foreach ($result['sources'] as $source) {
            $this->line('source_checked: '.$source['title'].' | '.$source['url']);
        }

        foreach ($result['warnings'] as $warning) {
            $this->warn($warning);
        }

        return self::SUCCESS;
    }
}
