<?php

namespace App\Services\Greplio;

readonly class AiReplyResolvedSettings
{
    /**
     * @param  array<int, string>  $forbiddenPhrases
     * @param  array<int, string>  $approvedPhrases
     */
    public function __construct(
        public bool $globalEnabled,
        public bool $enabled,
        public string $provider,
        public ?string $model,
        public string $promptVersion,
        public ?string $reasoningEffort,
        public ?int $maxOutputTokens,
        public string $seoMode,
        public ?string $tone,
        public string $approvalMode,
        public bool $allowAiForHighRisk,
        public bool $allowAiForCriticalRisk,
        public ?int $requireApprovalForRatingLte,
        public ?string $replyContactEmail,
        public ?string $replyContactPhone,
        public ?string $replyContactLabel,
        public bool $offlineResolutionEnabled,
        public array $forbiddenPhrases,
        public array $approvedPhrases,
        public string $source,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function safeMetadata(): array
    {
        return [
            'ai_reply_setting_source' => $this->source,
            'seo_mode' => $this->seoMode,
            'reply_contact_email' => $this->replyContactEmail,
            'reply_contact_phone' => $this->replyContactPhone,
            'reply_contact_label' => $this->replyContactLabel,
            'offline_resolution_enabled' => $this->offlineResolutionEnabled,
            'approval_mode' => $this->approvalMode,
            'provider' => $this->provider,
            'model' => $this->model,
            'global_ai_enabled' => $this->globalEnabled,
            'setting_enabled' => $this->enabled,
            'allow_ai_for_high_risk' => $this->allowAiForHighRisk,
            'allow_ai_for_critical_risk' => $this->allowAiForCriticalRisk,
            'require_approval_for_rating_lte' => $this->requireApprovalForRatingLte,
        ];
    }
}
