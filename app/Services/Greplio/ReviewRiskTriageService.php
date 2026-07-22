<?php

namespace App\Services\Greplio;

use App\Models\AiReplySetting;
use App\Models\BrandVoiceSetting;
use App\Models\IndustryOnboardingSetting;
use App\Models\ReviewRiskAlert;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class ReviewRiskTriageService
{
    public const TRIAGE_VERSION = 'v2';

    public const SOURCE_DETERMINISTIC = 'deterministic';

    public const SOURCE_AI = 'ai';

    public const SOURCE_DETERMINISTIC_FALLBACK = 'deterministic_fallback';

    public const SOURCE_FALLBACK = 'fallback';

    /**
     * Compute and optionally store triage for a single alert.
     *
     * @return array<string, mixed>
     */
    public function computeTriage(ReviewRiskAlert $alert, bool $force = false, bool $useAi = false): array
    {
        $existing = $alert->metadata['risk_alert_triage'] ?? null;
        $wasStale = $existing !== null && ($existing['version'] ?? '') !== self::TRIAGE_VERSION;

        if ($existing !== null && ! $force) {
            return ['skipped' => true, 'reason' => 'existing', 'alert_id' => $alert->id];
        }

        $brandVoice = BrandVoiceSetting::query()->where('tenant_id', $alert->tenant_id)->first();
        $industry = IndustryOnboardingSetting::query()->where('tenant_id', $alert->tenant_id)->first();
        $aiSetting = AiReplySetting::query()
            ->where('tenant_id', $alert->tenant_id)
            ->where(function ($q) use ($alert) {
                $q->whereNull('location_id')->orWhere('location_id', $alert->location_id);
            })
            ->orderByRaw('location_id IS NULL ASC')
            ->first();

        // Ensure fresh computation by clearing old triage before accessors read metadata
        $meta = $alert->metadata ?? [];
        unset($meta['risk_alert_triage']);
        $alert->metadata = $meta;

        // Try AI first when requested and configured
        if ($useAi && $this->aiTriageConfigured()) {
            try {
                $triage = $this->computeAiTriage($alert, $brandVoice, $industry, $aiSetting, $wasStale);
                $triage['triage_mode'] = 'ai_first';
                $triage['fallback_used'] = false;
                $triage['fallback_reason'] = null;

                $metadata = $alert->metadata ?? [];
                $metadata['risk_alert_triage'] = $triage;
                $alert->update(['metadata' => $metadata]);

                return ['created' => true, 'alert_id' => $alert->id, 'source' => $triage['source']];
            } catch (Throwable $exception) {
                Log::warning('greplio.risk_triage.ai_fallback', [
                    'tenant_id' => $alert->tenant_id,
                    'location_id' => $alert->location_id,
                    'alert_id' => $alert->id,
                    'exception_class' => $exception::class,
                    'exception_message' => $exception->getMessage(),
                ]);

                // Fall through to deterministic with fallback metadata
                $triage = $this->buildDeterministicTriage($alert, $brandVoice, $industry, $aiSetting, $wasStale);
                $triage['source'] = self::SOURCE_DETERMINISTIC_FALLBACK;
                $triage['triage_mode'] = 'ai_first';
                $triage['model'] = config('services.greplio.risk_triage_model');
                $triage['fallback_used'] = true;
                $triage['fallback_reason'] = $exception->getMessage();

                $metadata = $alert->metadata ?? [];
                $metadata['risk_alert_triage'] = $triage;
                $alert->update(['metadata' => $metadata]);

                return ['created' => true, 'alert_id' => $alert->id, 'source' => $triage['source']];
            }
        }

        $triage = $this->buildDeterministicTriage($alert, $brandVoice, $industry, $aiSetting, $wasStale);
        $triage['source'] = self::SOURCE_DETERMINISTIC;
        $triage['triage_mode'] = $useAi ? 'ai_first' : 'deterministic';
        $triage['model'] = $useAi ? config('services.greplio.risk_triage_model') : null;
        $triage['fallback_used'] = false;
        $triage['fallback_reason'] = null;

        if ($useAi && ! $this->aiTriageConfigured()) {
            $triage['quality_flags'][] = 'ai_requested_but_not_configured';
        }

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
        ?IndustryOnboardingSetting $industry,
        ?AiReplySetting $aiSetting,
        bool $wasStale = false,
    ): array {
        $review = $alert->review;
        $text = $review === null ? '' : (string) $review->review_text;
        $isRatingOnly = blank($text) || mb_strlen(trim($text)) < 10;

        $biggestRisk = $alert->getBiggestRiskAttribute();
        $severity = $alert->getCompositeSeverityAttribute();
        $nextStep = $alert->getRecommendedNextStepAttribute();
        $evidence = $alert->getEvidenceAttribute();
        $signals = $alert->getRiskSignalsAttribute();

        $isCritical = $severity === 'critical';
        $isHigh = $severity === 'high';
        $rating = $review?->rating ?? 0;

        $aiEnabled = $aiSetting?->enabled ?? false;
        $publicReplyAllowed = $aiEnabled;
        $humanReviewRequired = false;
        $qualityFlags = [];

        // Normalize: Low urgency label must not have medium or higher severity
        if ($biggestRisk === 'Low urgency' && in_array($severity, ['medium', 'high', 'critical'], true)) {
            $severity = 'low';
            $qualityFlags[] = 'severity_normalized_for_low_urgency';
        }

        if (! $aiEnabled) {
            $qualityFlags[] = 'ai_drafts_disabled';
        }

        if ($isCritical && $aiSetting !== null && ! $aiSetting->allow_ai_for_critical_risk) {
            $publicReplyAllowed = false;
            $qualityFlags[] = 'critical_public_reply_blocked';
        }

        if ($isHigh && $aiSetting !== null && ! $aiSetting->allow_ai_for_high_risk) {
            $publicReplyAllowed = false;
            $qualityFlags[] = 'high_public_reply_blocked';
        }

        if ($aiSetting !== null && $aiSetting->approval_mode === AiReplySetting::APPROVAL_ALWAYS_REVIEW) {
            $humanReviewRequired = true;
        }

        if ($aiSetting !== null && $rating <= $aiSetting->require_approval_for_rating_lte) {
            $humanReviewRequired = true;
        }

        if ($humanReviewRequired) {
            $qualityFlags[] = 'human_review_required';
        }

        if ($wasStale) {
            $qualityFlags[] = 'replaced_stale_triage';
        }

        $forbiddenHits = [];
        if ($brandVoice !== null && $brandVoice->forbidden_phrases !== null) {
            $lowerText = Str::lower($text);
            foreach ($brandVoice->forbidden_phrases as $phrase) {
                if (filled($phrase) && Str::contains($lowerText, Str::lower((string) $phrase))) {
                    $forbiddenHits[] = $phrase;
                }
            }
        }

        if ($forbiddenHits !== []) {
            $qualityFlags[] = 'forbidden_phrase_in_review';
        }

        $brandVoiceSnapshot = $brandVoice !== null ? [
            'business_type' => $industry?->industry ?? '',
            'business_type_label' => $this->businessTypeLabel($industry?->industry),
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
            'publishing_safety' => 'always_review',
        ] : null;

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
            'human_review_required' => $humanReviewRequired,
            'internal_manager_guidance' => $this->managerGuidance($biggestRisk, $severity, $brandVoice),
            'quality_flags' => $qualityFlags,
            'review_text' => Str::limit($text, 500),
            'rating' => $rating,
            'is_rating_only' => $isRatingOnly,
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
            'Food/service risk' => 'Review food/drink complaint. ',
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

    private function aiTriageConfigured(): bool
    {
        return (bool) config('services.greplio.risk_triage_ai_enabled', false)
            && filled(config('services.greplio.risk_triage_model'))
            && filled(config('services.greplio.openai_api_key', config('services.openai.api_key')));
    }

    /**
     * @return array<string, mixed>
     */
    private function computeAiTriage(
        ReviewRiskAlert $alert,
        ?BrandVoiceSetting $brandVoice,
        ?IndustryOnboardingSetting $industry,
        ?AiReplySetting $aiSetting,
        bool $wasStale = false,
    ): array {
        $model = config('services.greplio.risk_triage_model');
        $reasoningEffort = config('services.greplio.risk_triage_reasoning_effort') ?: 'low';
        $maxOutputTokens = $this->riskTriageMaxOutputTokens();
        $apiKey = (string) config('services.greplio.openai_api_key', config('services.openai.api_key'));
        $baseUrl = rtrim((string) config('services.greplio.openai_base_url', 'https://api.openai.com/v1'), '/');

        $review = $alert->review;
        $text = $review === null ? '' : (string) $review->review_text;
        $rating = $review?->rating ?? 0;
        $deterministicBaseline = $this->buildDeterministicTriage($alert, $brandVoice, $industry, $aiSetting, $wasStale);

        try {
            $response = Http::withToken($apiKey)
                ->acceptJson()
                ->asJson()
                ->connectTimeout(5)
                ->timeout(20)
                ->post($baseUrl.'/responses', array_filter([
                    'model' => $model,
                    'instructions' => $this->aiTriageInstructions(),
                    'input' => json_encode([
                        'task' => 'Triage this review risk alert. Return JSON only.',
                        'review_text' => Str::limit($text, 1200),
                        'rating' => $rating,
                        'biggest_risk' => $deterministicBaseline['biggest_risk_label'] ?? 'unknown',
                        'severity' => $deterministicBaseline['severity'] ?? 'unknown',
                        'evidence' => $deterministicBaseline['why_this_alert_exists'] ?? '',
                        'brand' => $deterministicBaseline['brand_voice_snapshot'] ?? null,
                    ], JSON_THROW_ON_ERROR),
                    'reasoning' => [
                        'text' => [
                            'format' => [
                                'type' => 'json_object',
                            ],
                        ],
                        'effort' => $reasoningEffort,
                    ],
                    'max_output_tokens' => $maxOutputTokens,
                ], fn (mixed $value): bool => $value !== null));
        } catch (ConnectionException) {
            throw new \RuntimeException('openai_risk_triage_network_error');
        }

        if ($response->failed()) {
            throw new \RuntimeException('openai_risk_triage_http_'.$response->status());
        }

        $payload = $response->json();
        $payload = is_array($payload) ? $payload : null;
        $rawText = $this->extractText($payload);
        $decoded = $this->safeDecodeJson($rawText);

        if (! is_array($decoded)) {
            // Log a short redacted excerpt for debugging
            Log::warning('greplio.risk_triage.invalid_json', [
                'alert_id' => $alert->id,
                'raw_preview' => mb_substr($rawText, 0, 200),
                'raw_length' => mb_strlen($rawText),
            ]);

            throw new \RuntimeException('openai_risk_triage_invalid_json');
        }

        return array_merge($deterministicBaseline, [
            'source' => self::SOURCE_AI,
            'model' => (string) $model,
            'reasoning_effort' => $reasoningEffort,
            'max_output_tokens' => $maxOutputTokens,
            'triage_mode' => 'ai_enabled',
            'ai_manager_guidance' => $decoded['internal_manager_guidance'] ?? $deterministicBaseline['internal_manager_guidance'],
            'ai_recommended_next_step' => $decoded['recommended_next_step'] ?? $deterministicBaseline['recommended_next_step'],
            'ai_risk_assessment' => $decoded['risk_assessment'] ?? null,
            'fallback_used' => false,
            'fallback_reason' => null,
        ]);
    }

    private function riskTriageMaxOutputTokens(): ?int
    {
        $value = config('services.greplio.risk_triage_max_output_tokens');

        return filled($value) ? (int) $value : null;
    }

    private function aiTriageInstructions(): string
    {
        return implode('
', [
            'You are a review risk triage assistant for Greplio. You analyze review risk alerts and provide management guidance.',
            'Return only strict JSON with keys: internal_manager_guidance, recommended_next_step, risk_assessment.',
            'internal_manager_guidance: One paragraph of actionable guidance for the business manager. Include specific next steps based on the risk type and severity.',
            'recommended_next_step: Short one-line action recommendation.',
            'risk_assessment: Brief assessment of the risk situation (2-3 sentences).',
            'Do not recommend specific refund amounts or legal actions.',
            'Do not recommend contacting the reviewer unless the business has an existing relationship.',
            'Be professional and helpful. Focus on de-escalation and constructive action.',
            'Do not include raw provider payloads, secrets, or API keys.',
        ]);
    }

    /**
     * @param  array<string, mixed>|null  $payload
     */
    /**
     * Attempt to decode JSON, with resilience for markdown fences and extra text.
     *
     * @return array<string, mixed>|null
     */
    private function safeDecodeJson(string $raw): ?array
    {
        // Strip markdown code fences: ```json ... ```
        $cleaned = preg_replace('/^```(?:json)?\s*\n?/m', '', $raw);
        $cleaned = preg_replace('/\n?```\s*$/m', '', $cleaned);
        $cleaned = trim($cleaned);

        // Try direct decode first
        $decoded = json_decode($cleaned, true);
        if (is_array($decoded)) {
            return $decoded;
        }

        // Try to extract first JSON object from mixed text
        if (preg_match('/\{[^{}]*(?:\{[^{}]*\}[^{}]*)*\}/s', $cleaned, $matches)) {
            $decoded = json_decode($matches[0], true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }

        return null;
    }

    private function extractText(?array $payload): string
    {
        $outputText = data_get($payload, 'output_text');

        if (is_string($outputText) && trim($outputText) !== '') {
            return trim($outputText);
        }

        foreach ((array) data_get($payload, 'output', []) as $output) {
            foreach ((array) data_get($output, 'content', []) as $content) {
                $text = data_get($content, 'text');

                if (is_string($text) && trim($text) !== '') {
                    return trim($text);
                }
            }
        }

        return '';
    }

    private function businessTypeLabel(?string $industry): string
    {
        return match ($industry) {
            'bar_pub' => 'Bar / Pub',
            'restaurant' => 'Restaurant',
            'cafe' => 'Cafe',
            'hotel' => 'Hotel',
            'healthcare' => 'Healthcare',
            'dental' => 'Dental',
            default => (string) ($industry ?? ''),
        };
    }
}
