<?php

namespace App\Services\Greplio;

use App\Models\AiReplySetting;
use App\Models\Location;
use App\Models\Review;
use App\Models\Tenant;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class AiReplySettingsResolver
{
    public function resolveForReview(Review $review): AiReplyResolvedSettings
    {
        $review->loadMissing(['location', 'tenant']);

        return $this->resolve(
            tenant: $review->tenant,
            location: $review->location,
        );
    }

    public function resolve(Tenant $tenant, ?Location $location = null): AiReplyResolvedSettings
    {
        if (! $this->settingsTableExists()) {
            Log::warning('Greplio AI reply settings table is missing; falling back to config defaults.', [
                'tenant_id' => $tenant->id,
                'location_id' => $location?->id,
            ]);

            return $this->fromConfig();
        }

        $setting = null;
        $source = 'config';

        if ($location !== null && $location->tenant_id === $tenant->id) {
            $setting = AiReplySetting::query()
                ->where('tenant_id', $tenant->id)
                ->where('location_id', $location->id)
                ->first();
            $source = $setting === null ? 'config' : 'location';
        }

        if ($setting === null) {
            $setting = AiReplySetting::query()
                ->where('tenant_id', $tenant->id)
                ->whereNull('location_id')
                ->first();
            $source = $setting === null ? 'config' : 'tenant';
        }

        return $setting === null
            ? $this->fromConfig()
            : $this->fromSetting($setting, $source);
    }

    private function fromConfig(): AiReplyResolvedSettings
    {
        $globalEnabled = $this->globalEnabled();
        $provider = (string) config('services.greplio.reply_draft_provider', 'rule_based');

        return new AiReplyResolvedSettings(
            globalEnabled: $globalEnabled,
            enabled: $globalEnabled && $provider === AiReplySetting::PROVIDER_OPENAI,
            provider: $provider,
            model: $this->configuredModel(),
            promptVersion: (string) config('services.greplio.ai_reply_prompt_version', 'v1'),
            reasoningEffort: $this->configuredReasoningEffort(),
            maxOutputTokens: $this->configuredMaxOutputTokens(),
            seoMode: AiReplySetting::SEO_BALANCED,
            tone: null,
            approvalMode: AiReplySetting::APPROVAL_ALWAYS_REVIEW,
            allowAiForHighRisk: true,
            allowAiForCriticalRisk: true,
            requireApprovalForRatingLte: 3,
            replyContactEmail: null,
            replyContactPhone: null,
            replyContactLabel: 'management team',
            offlineResolutionEnabled: true,
            forbiddenPhrases: [],
            approvedPhrases: [],
            source: 'config',
        );
    }

    private function fromSetting(AiReplySetting $setting, string $source): AiReplyResolvedSettings
    {
        $globalEnabled = $this->globalEnabled();

        return new AiReplyResolvedSettings(
            globalEnabled: $globalEnabled,
            enabled: $globalEnabled && $setting->enabled,
            provider: $setting->provider,
            model: $this->configuredModel(),
            promptVersion: $setting->prompt_version ?: (string) config('services.greplio.ai_reply_prompt_version', 'v1'),
            reasoningEffort: $this->configuredReasoningEffort(),
            maxOutputTokens: $this->configuredMaxOutputTokens(),
            seoMode: $setting->seo_mode ?: AiReplySetting::SEO_BALANCED,
            tone: $setting->tone,
            approvalMode: $setting->approval_mode ?: AiReplySetting::APPROVAL_ALWAYS_REVIEW,
            allowAiForHighRisk: (bool) $setting->allow_ai_for_high_risk,
            allowAiForCriticalRisk: (bool) $setting->allow_ai_for_critical_risk,
            requireApprovalForRatingLte: $setting->require_approval_for_rating_lte,
            replyContactEmail: $setting->reply_contact_email,
            replyContactPhone: $setting->reply_contact_phone,
            replyContactLabel: $setting->reply_contact_label ?: 'management team',
            offlineResolutionEnabled: (bool) $setting->offline_resolution_enabled,
            forbiddenPhrases: $this->cleanPhrases($setting->forbidden_phrases ?? []),
            approvedPhrases: $this->cleanPhrases($setting->approved_phrases ?? []),
            source: $source,
        );
    }

    private function globalEnabled(): bool
    {
        return (bool) config('services.greplio.ai_reply_drafts_enabled', false);
    }

    private function configuredModel(): ?string
    {
        $model = config('services.greplio.openai_reply_model', config('services.greplio.greplio_openai_model'));

        return filled($model) ? (string) $model : null;
    }

    private function configuredReasoningEffort(): string
    {
        $reasoningEffort = config('services.greplio.openai_reply_reasoning_effort', 'low');

        return filled($reasoningEffort) ? (string) $reasoningEffort : 'low';
    }

    private function configuredMaxOutputTokens(): ?int
    {
        $maxOutputTokens = config('services.greplio.openai_reply_max_output_tokens');

        return filled($maxOutputTokens) ? (int) $maxOutputTokens : null;
    }

    public function settingsTableExists(): bool
    {
        try {
            return Schema::hasTable('ai_reply_settings');
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * @param  array<int, mixed>  $phrases
     * @return array<int, string>
     */
    private function cleanPhrases(array $phrases): array
    {
        return array_values(array_filter(array_map(
            fn (mixed $phrase): string => trim((string) $phrase),
            $phrases,
        )));
    }
}
