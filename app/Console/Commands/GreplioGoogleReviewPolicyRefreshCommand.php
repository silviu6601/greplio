<?php

namespace App\Console\Commands;

use App\Services\Greplio\GooglePolicyValidationService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('greplio:google-review-policy-refresh {--dry-run} {--force}')]
#[Description('Refresh cached official Google review/content policy snapshots for reportable review validation.')]
class GreplioGoogleReviewPolicyRefreshCommand extends Command
{
    public function handle(GooglePolicyValidationService $policyValidationService): int
    {
        $result = $policyValidationService->refresh((bool) $this->option('dry-run'), (bool) $this->option('force'));

        $this->line('dry_run: '.($result['dry_run'] ? 'yes' : 'no'));
        $this->line('sources_checked: '.count($result['sources']));
        $this->line('sources_refreshed: '.$result['refreshed']);
        $this->line('sources_failed: '.$result['failed']);
        $this->line('policy_hash: '.$result['policy_hash']);
        $this->line('policy_source_status: '.$result['source_status']);
        $this->line('categories_found: '.count($policyValidationService->currentSnapshot()['policy_categories']));

        foreach ($result['sources'] as $source) {
            $this->line('source: '.$source['title'].' | '.$source['url']);
        }

        foreach ($result['warnings'] as $warning) {
            $this->warn($warning);
        }

        return self::SUCCESS;
    }
}
