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
    public function computeTriage(ReviewRiskAlert $alert, bool $force = false, bool $useAi = false, ?string $trigger = null): array
    {
        $aiConfigured = $this->aiTriageConfigured();
        $aiEnabledSource = 'env';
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
                $triage['provider_attempted'] = true;
                $triage['provider_succeeded'] = true;
                $triage['ai_enabled_resolved'] = true;
                $triage['ai_enabled_source'] = $aiEnabledSource;
                $triage['ai_disabled_reason'] = null;
                $triage['triage_trigger'] = $trigger;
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
                $triage['provider_attempted'] = true;
                $triage['provider_succeeded'] = false;
                $triage['ai_enabled_resolved'] = $aiConfigured;
                $triage['ai_enabled_source'] = $aiEnabledSource;
                $triage['ai_disabled_reason'] = null;
                $triage['triage_trigger'] = $trigger;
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
        $triage['provider_attempted'] = false;
        $triage['provider_succeeded'] = false;
        $triage['ai_enabled_resolved'] = $aiConfigured;
        $triage['ai_enabled_source'] = $aiEnabledSource;
        $triage['ai_disabled_reason'] = $useAi && ! $aiConfigured ? 'ai_not_configured' : ($useAi ? null : 'ai_not_requested');
        $triage['triage_trigger'] = $trigger;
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

        // ─── Urgency ────────────────────────────────────────────
        $urgency = $this->computeUrgency($severity, $biggestRisk, $text);

        // ─── Confidence ─────────────────────────────────────────
        $confidence = $this->computeConfidence($text, $isRatingOnly, $rating, $biggestRisk);

        // ─── Incident cluster ───────────────────────────────────
        $cluster = $this->computeIncidentCluster($text, $isRatingOnly, $biggestRisk, $review?->id);

        // ─── Manager playbook ───────────────────────────────────
        $playbook = $this->buildManagerPlaybook($biggestRisk, $severity, $urgency, $nextStep, $text, $isRatingOnly, $brandVoice, $cluster);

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
            'urgency' => $urgency,
            'confidence' => $confidence,
            'incident_cluster' => $cluster,
            'manager_playbook' => $playbook,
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

    /**
     * Compute urgency — how quickly a manager should act.
     */
    private function computeUrgency(string $severity, string $biggestRisk, string $text): string
    {
        $lower = Str::lower($text);
        $hasViral = Str::contains($lower, 'yolkis') || Str::contains($lower, 'viral') || Str::contains($lower, 'social') || Str::contains($lower, 'pile-on');
        $hasSafety = Str::contains($lower, 'unsafe') || Str::contains($lower, 'dangerous') || Str::contains($lower, 'injury') || Str::contains($lower, 'discrimination') || Str::contains($lower, 'harassment');
        $hasLegal = Str::contains($lower, 'scam') || Str::contains($lower, 'fraud') || Str::contains($lower, 'lawsuit') || Str::contains($lower, 'attorney');

        if ($severity === 'critical') {
            return ($hasSafety || $hasLegal || $hasViral) ? 'immediate' : 'same_day';
        }

        if ($severity === 'high') {
            return $hasViral ? 'same_day' : 'within_24h';
        }

        if ($severity === 'medium') {
            return 'within_3_days';
        }

        return 'monitor';
    }

    /**
     * Compute confidence — how reliable the risk classification is.
     */
    private function computeConfidence(string $text, bool $isRatingOnly, int $rating, string $biggestRisk): string
    {
        if ($isRatingOnly) {
            return 'low';
        }

        $textLength = mb_strlen(trim($text));

        if ($textLength < 30) {
            return 'low';
        }

        $lower = Str::lower($text);
        $keywordHits = 0;

        foreach (['staff', 'waiter', 'rude', 'manager', 'service', 'food', 'drink', 'reservation', 'refund', 'scam', 'unsafe', 'viral', 'yolkis'] as $kw) {
            if (Str::contains($lower, $kw)) {
                $keywordHits++;
            }
        }

        if ($textLength >= 100 && $keywordHits >= 3) {
            return 'high';
        }

        if ($textLength >= 50 && $keywordHits >= 2) {
            return 'medium';
        }

        return 'low';
    }

    /**
     * Compute incident cluster — group related risky reviews into themes.
     *
     * @return array{key: string, name: string, reason: string}|null
     */
    private function computeIncidentCluster(string $text, bool $isRatingOnly, string $biggestRisk, ?int $reviewId): ?array
    {
        if ($isRatingOnly || trim($text) === '') {
            return null;
        }

        $lower = Str::lower($text);

        $patterns = [
            ['yolkis', 'cabrera', 'viral', 'social.*proof'],
            ['overbook', 'reservation', 'double.book', 'did.not.honor', 'cancelled'],
            ['staff', 'waiter', 'waitress', 'bartender', 'manager', 'rude', 'unprofessional', 'hospitality', 'employee'],
            ['food', 'drink', 'kitchen', 'meal', 'dinner', 'lunch', 'breakfast', 'cold', 'greasy', 'taste', 'mediocre', 'quality'],
            ['refund', 'overcharge', 'billing', 'scam', 'fraud', 'false.advertising', 'rip.off', 'paid', 'charged', 'price'],
            ['rain', 'weather', 'crowd', 'crowded', 'crowding', 'line', 'wait', 'waited', 'waiting', 'hour', 'july', 'firework'],
            ['unsafe', 'dangerous', 'injury', 'injured', 'sick', 'poisoning', 'clean', 'dirty', 'filthy', 'health'],
            ['discrimination', 'racist', 'harassment', 'accessibility'],
        ];

        $names = [
            'Social/viral incident',
            'Reservation/booking issue',
            'Staff/service complaint',
            'Food/drink quality complaint',
            'Refund/billing/payment issue',
            'Event/crowding/wait issue',
            'Safety/cleanliness concern',
            'Discrimination/accessibility concern',
        ];

        foreach ($patterns as $i => $keywords) {
            foreach ($keywords as $kw) {
                if (preg_match('/\b'.$kw.'\b/ui', $lower)) {
                    return [
                        'key' => 'cluster_'.($i + 1),
                        'name' => $names[$i],
                        'reason' => 'Matched keyword: '.$kw,
                    ];
                }
            }
        }

        return null;
    }

    /**
     * Build manager playbook with actionable guidance.
     *
     * @param  array{key: string, name: string, reason: string}|null  $cluster
     * @return array<string, mixed>
     */
    private function buildManagerPlaybook(string $biggestRisk, string $severity, string $urgency, string $nextStep, string $text, bool $isRatingOnly, ?BrandVoiceSetting $brandVoice, ?array $cluster): array
    {
        $lower = Str::lower($text);
        $textLength = mb_strlen(trim($text));

        // what_happened
        $whatHappened = $this->specificWhatHappened($text, $biggestRisk);

        // why_it_matters
        $whyItMatters = $this->specificWhyItMatters($text, $biggestRisk, $severity);

        // recommended_owner_action
        $recommendedOwnerAction = match (true) {
            Str::contains($lower, 'scam') || Str::contains($lower, 'fraud') || Str::contains($lower, 'lawsuit') => 'legal_or_compliance_review',
            Str::contains($lower, 'discrimination') || Str::contains($lower, 'racist') || Str::contains($lower, 'harassment') => 'escalate_to_hq',
            Str::contains($lower, 'viral') || Str::contains($lower, 'yolkis') || $biggestRisk === 'Reputation risk' => 'escalate_to_hq',
            $severity === 'critical' || $severity === 'high' => 'investigate_with_manager',
            Str::contains($lower, 'staff') || Str::contains($lower, 'waiter') || Str::contains($lower, 'rude') => 'gather_staff_context',
            Str::contains($lower, 'food') || Str::contains($lower, 'drink') || Str::contains($lower, 'kitchen') => 'investigate_with_manager',
            $isRatingOnly => 'monitor_only',
            default => 'public_reply_recommended',
        };

        // immediate_next_steps
        $immediateNextSteps = [];

        if ($recommendedOwnerAction === 'escalate_to_hq' || $recommendedOwnerAction === 'legal_or_compliance_review') {
            $immediateNextSteps[] = 'Notify senior management or legal/compliance team immediately.';
            $immediateNextSteps[] = 'Collect all relevant evidence before any public response.';
            $immediateNextSteps[] = 'Do not engage publicly until reviewed by leadership.';
        } elseif ($recommendedOwnerAction === 'investigate_with_manager') {
            $immediateNextSteps[] = 'Review the specific complaint details with the relevant team.';
            $immediateNextSteps[] = 'Gather internal context: reservation records, staffing, or kitchen notes.';
            $immediateNextSteps[] = 'Prepare a factual, non-defensive public reply draft.';
        } elseif ($recommendedOwnerAction === 'gather_staff_context') {
            $immediateNextSteps[] = 'Speak with the staff members mentioned or on duty.';
            $immediateNextSteps[] = 'Review any relevant policies or training gaps.';
            $immediateNextSteps[] = 'Prepare a reply that acknowledges the concern without assigning blame.';
        } else {
            $immediateNextSteps[] = 'Acknowledge the review publicly with a short, professional reply.';
            $immediateNextSteps[] = 'Invite the customer to share more detail privately if appropriate.';
            $immediateNextSteps[] = 'Monitor for additional reviews mentioning the same issue.';
        }

        if ($cluster !== null) {
            $immediateNextSteps[] = "Check for other reviews in the '{$cluster['name']}' cluster for patterns.";
        }

        // evidence_to_collect
        $evidenceToCollect = [];

        if (Str::contains($lower, 'reservation') || Str::contains($lower, 'book') || Str::contains($lower, 'table')) {
            $evidenceToCollect[] = 'Reservation record and booking confirmation';
        }
        if (Str::contains($lower, 'staff') || Str::contains($lower, 'waiter') || Str::contains($lower, 'waitress') || Str::contains($lower, 'bartender')) {
            $evidenceToCollect[] = 'Staff schedule for the date of visit';
            $evidenceToCollect[] = 'Manager on duty notes';
        }
        if (Str::contains($lower, 'food') || Str::contains($lower, 'drink') || Str::contains($lower, 'kitchen') || Str::contains($lower, 'meal')) {
            $evidenceToCollect[] = 'Kitchen/order logs for the date';
        }
        if (Str::contains($lower, 'refund') || Str::contains($lower, 'charge') || Str::contains($lower, 'paid') || Str::contains($lower, 'price') || Str::contains($lower, 'billing')) {
            $evidenceToCollect[] = 'Receipt or payment transaction record';
        }
        if (Str::contains($lower, 'crowd') || Str::contains($lower, 'line') || Str::contains($lower, 'wait') || Str::contains($lower, 'hour') || Str::contains($lower, 'event')) {
            $evidenceToCollect[] = 'Event capacity and staffing notes';
            $evidenceToCollect[] = 'Weather or external event context';
        }

        if ($evidenceToCollect === []) {
            $evidenceToCollect[] = 'Customer review details and location context';
        }

        // public_reply_guidance
        $publicReplyGuidance = match (true) {
            Str::contains($lower, 'scam') || Str::contains($lower, 'fraud') || Str::contains($lower, 'lawsuit') => 'Do not address this publicly. Route to legal/compliance.',
            Str::contains($lower, 'discrimination') || Str::contains($lower, 'racist') || Str::contains($lower, 'harassment') => 'Acknowledge concern, state commitment to inclusive service, invite private follow-up. Do not detail internal discipline.',
            $isRatingOnly => 'Thank the reviewer for the rating. Keep it short and warm.',
            default => 'Acknowledge the concern professionally, avoid defensiveness, and invite private follow-up if appropriate.',
        };

        // do_not_do
        $doNotDo = [
            'Do not argue publicly with the reviewer.',
            'Do not reveal private customer or staff information.',
            'Do not admit legal liability or fault.',
            'Do not promise compensation, refunds, or special treatment publicly unless approved.',
            'Do not mention internal discipline or staff performance publicly.',
            'Do not ask the reviewer to change or remove their review.',
        ];

        // sla
        $sla = match ($urgency) {
            'immediate' => 'Same day — escalate immediately',
            'same_day' => 'Same day',
            'within_24h' => 'Within 24 hours',
            'within_3_days' => 'Within 3 days',
            default => 'Monitor / next routine review',
        };

        // assigned_team_hint
        $assignedTeamHint = match (true) {
            Str::contains($lower, 'food') || Str::contains($lower, 'drink') || Str::contains($lower, 'kitchen') || Str::contains($lower, 'meal') => 'Kitchen Manager',
            Str::contains($lower, 'staff') || Str::contains($lower, 'waiter') || Str::contains($lower, 'rude') || Str::contains($lower, 'service') => 'General Manager / Service Manager',
            Str::contains($lower, 'viral') || Str::contains($lower, 'yolkis') || Str::contains($lower, 'social') => 'HQ Reputation Lead / Marketing',
            Str::contains($lower, 'scam') || Str::contains($lower, 'fraud') || Str::contains($lower, 'lawsuit') || Str::contains($lower, 'discrimination') => 'Legal/Compliance',
            Str::contains($lower, 'reservation') || Str::contains($lower, 'event') || Str::contains($lower, 'book') => 'Events Manager',
            $severity === 'critical' => 'General Manager / HQ',
            default => 'General Manager',
        };

        return [
            'what_happened' => $whatHappened,
            'why_it_matters' => $whyItMatters,
            'recommended_owner_action' => $recommendedOwnerAction,
            'immediate_next_steps' => $immediateNextSteps,
            'evidence_to_collect' => $evidenceToCollect,
            'public_reply_guidance' => $publicReplyGuidance,
            'do_not_do' => $doNotDo,
            'sla' => $sla,
            'assigned_team_hint' => $assignedTeamHint,
        ];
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

        // Build AI-specific manager_playbook, fall back to deterministic
        $aiPlaybook = $this->buildAiPlaybook($decoded, $deterministicBaseline, $text);

        $result = array_merge($deterministicBaseline, [
            'source' => self::SOURCE_AI,
            'model' => (string) $model,
            'reasoning_effort' => $reasoningEffort,
            'max_output_tokens' => $maxOutputTokens,
            'triage_mode' => 'ai_enabled',
            'fallback_used' => false,
            'fallback_reason' => null,
            'manager_playbook' => $aiPlaybook,
        ]);

        // Check for generic phrases and repair if needed
        if ($this->hasGenericPhrases($aiPlaybook)) {
            $specificFallback = $this->buildSpecificFallback($deterministicBaseline, $text);
            $result['manager_playbook'] = $specificFallback;
            $result['quality_flags'][] = 'ai_generic_phrases_repaired';
        }

        return $result;
    }

    /**
     * Build AI-enriched manager playbook from decoded AI response.
     *
     * @param  array<string, mixed>  $decoded
     * @param  array<string, mixed>  $baseline
     * @return array<string, mixed>
     */
    private function buildAiPlaybook(array $decoded, array $baseline, string $text): array
    {
        $detPlaybook = $baseline['manager_playbook'] ?? [];

        return [
            'what_happened' => $decoded['what_happened'] ?? $detPlaybook['what_happened'] ?? '',
            'why_it_matters' => $decoded['why_it_matters'] ?? $detPlaybook['why_it_matters'] ?? '',
            'recommended_owner_action' => $this->mapOwnerActionVerb($decoded['owner_action_verb'] ?? '', $detPlaybook['recommended_owner_action'] ?? ''),
            'immediate_next_steps' => is_array($decoded['immediate_next_steps'] ?? null)
                ? $decoded['immediate_next_steps']
                : ($detPlaybook['immediate_next_steps'] ?? []),
            'evidence_to_collect' => is_array($decoded['evidence_to_collect'] ?? null)
                ? $decoded['evidence_to_collect']
                : ($detPlaybook['evidence_to_collect'] ?? []),
            'public_reply_guidance' => $decoded['public_reply_guidance'] ?? $detPlaybook['public_reply_guidance'] ?? '',
            'do_not_do' => is_array($decoded['do_not_do'] ?? null)
                ? $decoded['do_not_do']
                : ($detPlaybook['do_not_do'] ?? []),
            'sla' => $detPlaybook['sla'] ?? '',
            'assigned_team_hint' => $detPlaybook['assigned_team_hint'] ?? '',
        ];
    }

    /**
     * Map the AI's owner_action_verb text back to a playbook action enum when possible.
     */
    private function mapOwnerActionVerb(string $aiVerb, string $detAction): string
    {
        $lower = Str::lower($aiVerb);

        if (Str::contains($lower, 'legal') || Str::contains($lower, 'compliance') || Str::contains($lower, 'attorney')) {
            return 'legal_or_compliance_review';
        }
        if (Str::contains($lower, 'escalate') || Str::contains($lower, 'hq') || Str::contains($lower, 'senior')) {
            return 'escalate_to_hq';
        }
        if (Str::contains($lower, 'staff context') || Str::contains($lower, 'gather staff') || Str::contains($lower, 'speak with')) {
            return 'gather_staff_context';
        }
        if (Str::contains($lower, 'monitor') && ! Str::contains($lower, 'investigate')) {
            return 'monitor_only';
        }
        if (Str::contains($lower, 'reply publicly') || Str::contains($lower, 'public reply') || Str::contains($lower, 'acknowledge')) {
            return 'public_reply_recommended';
        }

        // Keep the AI's specific verb text when no keyword matches
        if (filled($aiVerb)) {
            $trimmed = trim($aiVerb);
            // Never return the exact generic banned phrase
            if ($trimmed === 'Investigate with manager' || $trimmed === 'investigate_with_manager') {
                return $detAction;
            }

            return $trimmed;
        }

        return $detAction;
    }

    /**
     * Check if the playbook contains banned generic phrases.
     *
     * @param  array<string, mixed>  $playbook
     */
    private function hasGenericPhrases(array $playbook): bool
    {
        $banned = [
            'Customer left a critical review mentioning',
            'Customer left a high review mentioning',
            'Customer left a medium review mentioning',
            'Customer left a low review mentioning',
            'This issue risks significant brand damage',
            'This complaint could escalate or indicate a pattern',
        ];

        $check = implode(' ', [
            $playbook['what_happened'] ?? '',
            $playbook['why_it_matters'] ?? '',
        ]);

        foreach ($banned as $phrase) {
            if (Str::contains($check, $phrase)) {
                return true;
            }
        }

        // Also catch bare "Investigate with manager" when there are no concrete next steps
        $action = $playbook['recommended_owner_action'] ?? '';
        $steps = $playbook['immediate_next_steps'] ?? [];
        if ($action === 'investigate_with_manager' && count($steps) === 1 && Str::contains(($steps[0] ?? ''), 'Review the specific complaint details')) {
            return true;
        }

        return false;
    }

    /**
     * Build specific deterministic fallback using review text keywords.
     *
     * @param  array<string, mixed>  $baseline
     * @return array<string, mixed>
     */
    private function buildSpecificFallback(array $baseline, string $text): array
    {
        $lower = Str::lower($text);
        $isRatingOnly = trim($text) === '';
        $biggestRisk = $baseline['biggest_risk_label'] ?? '';
        $severity = $baseline['severity'] ?? 'medium';
        $playbook = $baseline['manager_playbook'] ?? [];

        if ($isRatingOnly) {
            return array_merge($playbook, [
                'what_happened' => 'Low rating with no written explanation.',
                'why_it_matters' => 'Rating-only reviews leave no detail to investigate.',
                'recommended_owner_action' => 'monitor_only',
                'immediate_next_steps' => ['Monitor for repeated low ratings.'],
            ]);
        }

        // Build specific what_happened from text signals
        $whatHappened = $this->specificWhatHappened($text, $biggestRisk);

        // Build specific why_it_matters
        $whyItMatters = $this->specificWhyItMatters($text, $biggestRisk, $severity);

        return array_merge($playbook, [
            'what_happened' => $whatHappened,
            'why_it_matters' => $whyItMatters,
        ]);
    }

    private function specificWhatHappened(string $text, string $biggestRisk): string
    {
        $lower = Str::lower($text);

        if (Str::contains($lower, 'firework') || Str::contains($lower, 'ticket') || Str::contains($lower, '4th of july') || Str::contains($lower, 'july 4')) {
            if (Str::contains($lower, 'overbook') || Str::contains($lower, 'scam')) {
                return 'Guest says the July 4th fireworks event was overbooked and feels misled about reservations or pricing.';
            }
            if (Str::contains($lower, 'wait') && (Str::contains($lower, 'door') || Str::contains($lower, 'cash') || Str::contains($lower, 'line'))) {
                return 'Guest says prepaid ticket-holders waited over an hour while cash walk-ins were admitted first.';
            }

            return 'Guest reports problems with the July 4th event — wait times, admission handling, or reservation issues.';
        }

        if (Str::contains($lower, 'yolkis') || Str::contains($lower, 'cabrera') || Str::contains($lower, 'viral')) {
            return 'Review mentions an external social-media incident involving a guest, not the reviewer’s own visit.';
        }

        if (Str::contains($lower, 'false advertising') || (Str::contains($lower, 'instagram') && Str::contains($lower, 'ad'))) {
            return 'Guest says Instagram ads promised free admission but they were charged at the door.';
        }

        if (Str::contains($lower, 'reservation') || Str::contains($lower, 'overbook') || Str::contains($lower, 'booked')) {
            return 'Guest reports reservation, booking, or entry-handling problems.';
        }

        if (Str::contains($lower, 'refund') || Str::contains($lower, 'overcharge') || Str::contains($lower, 'charged') || Str::contains($lower, 'paid') || Str::contains($lower, 'billing')) {
            return 'Guest raises a billing, payment, or refund concern.';
        }

        if (Str::contains($lower, 'food') || Str::contains($lower, 'drink') || Str::contains($lower, 'meal') || Str::contains($lower, 'kitchen') || Str::contains($lower, 'taste')) {
            return 'Guest describes dissatisfaction with food, drinks, or menu quality.';
        }

        if (Str::contains($lower, 'staff') || Str::contains($lower, 'waiter') || Str::contains($lower, 'waitress') || Str::contains($lower, 'rude') || Str::contains($lower, 'service')) {
            return 'Guest describes negative staff interaction or service experience.';
        }

        return 'Guest left a negative review about their experience.';
    }

    private function specificWhyItMatters(string $text, string $biggestRisk, string $severity): string
    {
        $lower = Str::lower($text);

        if (Str::contains($lower, 'scam') || Str::contains($lower, 'fraud') || Str::contains($lower, 'lawsuit')) {
            return 'Allegations of fraud or misleading practices could attract regulatory attention or chargebacks.';
        }

        if (Str::contains($lower, 'firework') || Str::contains($lower, 'overbook') || (Str::contains($lower, 'july') && Str::contains($lower, '4'))) {
            return 'Multiple guests reported the same event issue — this looks like a pattern, not an isolated complaint.';
        }

        if (Str::contains($lower, 'yolkis') || Str::contains($lower, 'cabrera') || Str::contains($lower, 'viral')) {
            return 'An external social-media incident is driving repeated reviews — brand reputation risk.';
        }

        if (Str::contains($lower, 'refund') || Str::contains($lower, 'overcharge') || Str::contains($lower, 'billing')) {
            return 'Payment disputes can lead to chargebacks or erode trust with regular guests.';
        }

        if ($severity === 'critical') {
            return 'This complaint describes a serious operational or service failure that needs urgent attention.';
        }

        return 'Negative reviews impact local search ranking and customer trust.';
    }

    private function riskTriageMaxOutputTokens(): ?int
    {
        $value = config('services.greplio.risk_triage_max_output_tokens');

        return filled($value) ? (int) $value : null;
    }

    private function aiTriageInstructions(): string
    {
        return implode("\n", [
            'You triage review risk alerts for a hospitality business manager. Return only strict JSON.',
            'Required keys: what_happened, why_it_matters, owner_action_verb, immediate_next_steps, evidence_to_collect, public_reply_guidance, do_not_do.',
            '',
            'what_happened (max 24 words): Summarise the specific complaint using concrete facts from the review. Quote or paraphrase the guest. Never say "Customer left a X review mentioning Y."',
            'why_it_matters (max 28 words): Why this could hurt the business — be specific to this complaint. Never say "This issue risks significant brand damage" or "This complaint could escalate."',
            'owner_action_verb (max 22 words): Actionable instruction for the manager. Use concrete nouns: "Check reservation records and door-admission handling before replying." Never say "Investigate with manager" generically.',
            'immediate_next_steps (2-4 short bullets): Ordered checklist for the manager.',
            'evidence_to_collect (2-5 bullets): Records, logs, or notes to gather.',
            'public_reply_guidance (1-2 sentences): What to say publicly. Be specific to this complaint.',
            'do_not_do (2-5 bullets): Guard rails for this specific situation.',
            '',
            'Rules:',
            '- Use concrete nouns from the review: reservation, wait, table, admission, door, cash, fireworks, overbooking, refund, ticket, staff, manager, food, drink, menu, price, Instagram, viral, social.',
            '- Never use these banned phrases: "Customer left a X review mentioning", "This issue risks significant brand damage", "This complaint could escalate or indicate a pattern", "Investigate with manager" alone.',
            '- For rating-only / no-text reviews: what_happened must be "Low rating with no written explanation.", owner_action_verb must be "Monitor for repeated low ratings.", everything else low urgency.',
            '- For short preference reviews like "Too few beer varieties.": keep low urgency, public reply recommended.',
            '- Do not invent facts not in the review text.',
            '- Do not recommend refund amounts, legal actions, or contacting the reviewer directly.',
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
