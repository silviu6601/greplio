<?php

namespace App\Console\Commands;

use App\Models\Location;
use App\Models\Tenant;
use App\Services\Greplio\AiReplySettingsResolver;
use App\Services\Greplio\ReviewReplies\OpenAiReviewReplyDiagnostics;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('greplio:doctor-ai-reply-settings {--tenant-id=} {--location-id=}')]
#[Description('Print safe resolved Greplio AI reply settings without calling OpenAI.')]
class GreplioDoctorAiReplySettingsCommand extends Command
{
    public function handle(AiReplySettingsResolver $resolver, OpenAiReviewReplyDiagnostics $diagnostics): int
    {
        if (! filled($this->option('tenant-id'))) {
            $this->error('The --tenant-id option is required.');

            return self::INVALID;
        }

        $tenant = Tenant::query()->whereKey((int) $this->option('tenant-id'))->first();

        if ($tenant === null) {
            $this->error('No tenant was found for the provided tenant id.');

            return self::FAILURE;
        }

        $location = null;

        if (filled($this->option('location-id'))) {
            $location = Location::query()
                ->where('tenant_id', $tenant->id)
                ->whereKey((int) $this->option('location-id'))
                ->first();

            if ($location === null) {
                $this->error('No location was found for the provided tenant and location id.');

                return self::FAILURE;
            }
        }

        $settings = $resolver->resolve($tenant, $location);

        $this->line('table_exists: '.($resolver->settingsTableExists() ? 'yes' : 'no'));
        $this->line('global_ai_enabled: '.($settings->globalEnabled ? 'yes' : 'no'));
        $this->line('setting_source: '.$settings->source);
        $this->line('enabled: '.($settings->enabled ? 'yes' : 'no'));
        $this->line('provider: '.$settings->provider);
        $this->line('has_platform_api_key: '.(filled($diagnostics->apiKey()) ? 'yes' : 'no'));
        $this->line('model: '.($settings->model ?: 'not_configured'));
        $this->line('seo_mode: '.$settings->seoMode);
        $this->line('approval_mode: '.$settings->approvalMode);
        $this->line('allow_ai_for_high_risk: '.($settings->allowAiForHighRisk ? 'yes' : 'no'));
        $this->line('allow_ai_for_critical_risk: '.($settings->allowAiForCriticalRisk ? 'yes' : 'no'));
        $this->line('require_approval_for_rating_lte: '.($settings->requireApprovalForRatingLte ?? 'none'));

        return self::SUCCESS;
    }
}
