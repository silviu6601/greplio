<?php

namespace App\Console\Commands;

use App\Services\Greplio\GoogleReviewPolicySourceService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('greplio:doctor-google-review-policies')]
#[Description('Print safe Google review policy source status without raw HTML or secrets.')]
class GreplioDoctorGoogleReviewPoliciesCommand extends Command
{
    public function handle(GoogleReviewPolicySourceService $policySourceService): int
    {
        $this->line('refresh_enabled: '.($policySourceService->refreshEnabled() ? 'yes' : 'no'));
        $this->line('refresh_days: '.$policySourceService->refreshDays());
        $this->line('policy_source_version: '.$policySourceService->policySourceVersion());

        foreach ($policySourceService->sources() as $source) {
            $this->line('source_title: '.$source['title']);
            $this->line('source_type: '.$source['source_type']);
            $this->line('source_url: '.$source['url']);
            $this->line('last_checked_at: '.($source['last_checked_at'] ?? 'bundled'));
            $this->line('version_hash_present: '.(filled($source['version_hash'] ?? null) ? 'yes' : 'no'));
        }

        return self::SUCCESS;
    }
}
