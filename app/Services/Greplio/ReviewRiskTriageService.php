<?php

namespace App\Services\Greplio;

use App\Models\AiReplySetting;
use App\Models\BrandVoiceSetting;
use App\Models\ReviewRiskAlert;
use Illuminate\Support\Str;

class ReviewRiskTriageService
{
    public const TRIAGE_VERSION = 'v1';

    public const SOURCE_DETERMINISTIC = 'deterministic';

    public const SOURCE_AI = 'ai';

    public const SOURCE_FALLBACK = 'fallback';

    /**
     * Compute and optionally store triage for a single alert.
     *
     * @return array<string, mixed>
     */
    public function computeTriage(ReviewRiskAlert $alert, bool $force = false, bool $useAi = false): array
    {
        $existing = $alert->metadata['risk_alert_triage'] ?? null;

        if ($existing !== null && ! $force) {
            return ['skipped' => true, 'reason' => 'existing', 'alert_id' => $alert->id];
        }

        $review = $alert->review;
        $brandVoice = BrandVoiceSetting::query()->where('tenant_id', $alert->tenant_id)->first();
        $aiSetting = AiReplySetting::query()
            ->where('tenant_id', $alert->tenant_id)
            ->where(function ($q) use ($alert) {
                $q->whereNull('location_id')->orWhere('location_id', $alert->location_id);
            })
            ->orderByRaw('location_id IS NULL ASC')
            ->first();

        $triage = $this->buildDeterministicTriage($alert, $brandVoice, $aiSetting);
        $triage['source'] = self::SOURCE_DETERMINISTIC;
        $triage['model'] = null;

        if ($useAi) {
            // AI deferred — save deterministic and note AI was not called
            $triage['quality_flags'][] = 'ai_requested_but_not_called';
        }

        // Store
        $metadata = $alert->metadata ?? [];
        $metadata['risk_alert_triage'] = $triage;
        $alert->update(['metadata' => $metadata]);

        return ['created' => true, 'alert_id' => $alert->id, 'source' => $triage['source']];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildDeterministicTriage(
        ReviewRiskAlert $alert,
        ?BrandVoiceSetting $brandVoice,
        ?AiReplySetting $aiSetting
    ): array {
        $review = $alert->review;
        $text = $review === null ? '' : (string) $review->review_text;

        $biggestRisk = $alert->getBiggestRiskAttribute();
        $severity = $alert->getCompositeSeverityAttribute();
        $nextStep = $alert->getRecommendedNextStepAttribute();
        $evidence = $alert->getEvidenceAttribute();
        $signals = $alert->getRiskSignalsAttribute();

        $isHighOrCritical = in_array($severity, ['high', 'critical'], true);

        // Public reply allowed check
        $publicReplyAllowed = true;

        if ($aiSetting !== null && ! $aiSetting->enabled) {
            $publicReplyAllowed = false;
        }

        if ($isHighOrCritical && $aiSetting !== null && ! $aiSetting->allow_ai_for_high_risk) {
            $publicReplyAllowed = false;
        }

        // Build brand voice snapshot
        $brandVoiceSnapshot = $brandVoice !== null ? [
            'business_type' => null,
            'tone' => $brandVoice->tone,
            'approved_phrases' => $brandVoice->approved_phrases ?? [],
            'forbidden_phrases' => $brandVoice->forbidden_phrases ?? [],
            'compliance_notes' => $brandVoice->compliance_notes,
            'default_apology_style' => $brandVoice->default_apology_style,
        ] : null;

        $aiSnapshot = $aiSetting !== null ? [
            'enabled' => $aiSetting->enabled,
            'approval_mode' => $aiSetting->approval_mode,
            'require_approval_for_rating_lte' => $aiSetting->require_approval_for_rating_lte,
            'allow_ai_for_high_risk' => $aiSetting->allow_ai_for_high_risk,
            'allow_ai_for_critical_risk' => $aiSetting->allow_ai_for_critical_risk,
        ] : null;

        // Check forbidden phrases in review text
        $forbiddenHits = [];
        if ($brandVoice !== null && $brandVoice->forbidden_phrases !== null) {
            $lowerText = Str::lower($text);

            foreach ($brandVoice->forbidden_phrases as $phrase) {
                if (filled($phrase) && Str::contains($lowerText, Str::lower((string) $phrase))) {
                    $forbiddenHits[] = $phrase;
                }
            }
        }

        $qualityFlags = [];

        if ($forbiddenHits !== []) {
            $qualityFlags[] = 'forbidden_phrase_in_review';
        }

        if ($isHighOrCritical && ! $publicReplyAllowed) {
            $qualityFlags[] = 'high_or_critical_public_reply_blocked';
        }

        return [
            'version' => self::TRIAGE_VERSION,
            'generated_at' => now()->toIso8601String(),
            'source' => self::SOURCE_DETERMINISTIC,
            'model' => null,
            'brand_voice_snapshot' => $brandVoiceSnapshot,
            'ai_reply_snapshot' => $aiSnapshot,
            'biggest_risk_label' => $biggestRisk,
            'severity' => $severity,
            'recommended_next_step' => $nextStep,
            'why_this_alert_exists' => $evidence,
            'secondary_signals' => $signals,
            'public_reply_allowed' => $publicReplyAllowed,
            'internal_manager_guidance' => $this->managerGuidance($biggestRisk, $severity, $brandVoice),
            'quality_flags' => $qualityFlags,
            'review_text' => Str::limit($text, 500),
            'rating' => $review?->rating,
            'is_rating_only' => blank($text),
        ];
    }

    private function managerGuidance(string $biggestRisk, string $severity, ?BrandVoiceSetting $brandVoice): string
    {
        $tone = $brandVoice?->tone ?? 'professional';

        $base = match ($biggestRisk) {
            'Service recovery risk' => 'Review refund/payment options. ',
            'Event operations risk' => 'Review event/reservation operations. ',
            'Compliance concern' => 'Review policies for compliance. ',
            'Staff/service risk' => 'Review staff/service handling. ',
            'Reputation risk' => 'Assess brand impact before responding. ',
            'Keyword match' => 'Check keyword match context. ',
            'Low rating' => 'Monitor for patterns. ',
            'Low urgency' => 'No immediate action needed. ',
            default => 'Review and triage. ',
        };

        $base .= "Use {$tone} tone when replying.";

        if ($severity === 'critical') {
            $base .= ' Escalate to senior management.';
        }

        return $base;
    }
}
