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
        $whatHappened = $isRatingOnly
            ? 'Rating-only review with no written text.'
            : sprintf('Customer left a %s review mentioning %s.', $severity, match ($biggestRisk) {
                'Service recovery risk' => 'billing/payment/refund concerns',
                'Event operations risk' => 'reservation or event operations issues',
                'Compliance concern' => 'safety, discrimination, or legal concerns',
                'Staff/service risk' => 'staff or service complaints',
                'Food/service risk' => 'food or drink quality complaints',
                'Reputation risk' => 'potential brand or social media risks',
                default => 'a concern',
            });

        // why_it_matters
        $whyItMatters = match (true) {
            Str::contains($lower, 'viral') || Str::contains($lower, 'yolkis') || Str::contains($lower, 'social') => 'Potential viral/social amplification could harm brand reputation.',
            $severity === 'critical' => 'This issue risks significant brand damage, legal exposure, or customer loss.',
            $severity === 'high' => 'This complaint could escalate or indicate a pattern.',
            Str::contains($lower, 'refund') || Str::contains($lower, 'scam') => 'Payment disputes can lead to chargebacks or regulatory issues.',
            default => 'Negative reviews affect local search ranking and customer trust.',
        };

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
