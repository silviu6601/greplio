<?php

namespace App\Console\Commands;

use App\Services\Greplio\GoogleReviewPolicySourceService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('greplio:refresh-google-review-policy-sources')]
#[Description('Refresh bundled Google review policy source metadata when official-source refresh is enabled.')]
class GreplioRefreshGoogleReviewPolicySourcesCommand extends Command
{
    public function handle(GoogleReviewPolicySourceService $policySourceService): int
    {
        $result = $policySourceService->refreshOfficialSources();

        $this->line('refresh_enabled: '.($policySourceService->refreshEnabled() ? 'yes' : 'no'));
        $this->line('refresh_skipped: '.($result['skipped'] ? 'yes' : 'no'));
        $this->line('sources_configured: '.count($result['sources']));
        $this->line('sources_refreshed: '.$result['refreshed']);
        $this->line('sources_failed: '.$result['failed']);

        return self::SUCCESS;
    }
}
