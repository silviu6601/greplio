<?php

namespace App\Services\Greplio\ProfileManager;

use App\Constants\GoogleProfileManager;
use App\Support\Greplio\ProfileManager\GoogleProfileActionRules;

/**
 * Step 28A — the normalized, contract-checked Google Profile Manager plan.
 *
 * The AI proposes; this class enforces the bounded vocabulary, the honest
 * action capability and the grounded-wording rules before anything is stored
 * for human review.
 */
class GoogleProfileManagerResult
{
    /**
     * KISS contract: one obvious top action and at most three next actions.
     * Everything else stays available internally as a deferred finding.
     */
    public const MAX_OTHER_ACTIONS = 3;

    /**
     * @param  array<string, mixed>|null  $topAction
     * @param  array<int, array<string, mixed>>  $otherActions
     * @param  array<int, array<string, mixed>>  $deferredActions
     * @param  array<int, array<string, mixed>>  $contextSignals
     * @param  array<int, string>  $whatIsGood
     * @param  array<int, array<string, mixed>>  $warnings
     * @param  array<string, mixed>  $capabilityAudit
     * @param  array<string, mixed>  $meta
     */
    public function __construct(
        public readonly bool $contractValid,
        public readonly ?array $topAction,
        public readonly array $otherActions,
        public readonly array $whatIsGood,
        public readonly array $warnings,
        public readonly array $capabilityAudit,
        public readonly array $deferredActions = [],
        public readonly array $contextSignals = [],
        public readonly array $meta = [],
        public readonly ?string $failureReason = null,
    ) {}

    public function state(): string
    {
        return (string) ($this->meta['profile_state'] ?? GoogleProfileManager::STATE_IMPROVE);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function orderedActions(): array
    {
        return array_values(array_filter(
            array_merge([$this->topAction], $this->otherActions),
            fn ($action): bool => is_array($action),
        ));
    }

    /**
     * @param  array<string, mixed>  $parsed
     * @param  array<string, mixed>  $meta
     * @param  array<string, mixed>  $facts
     */
    public static function fromStructured(array $parsed, array $meta, array $facts): self
    {
        $state = self::normalizeState($parsed['profile_state'] ?? null);
        $claimEvidenceStrong = ($facts['verified_profile']['claimed_evidence']['value'] ?? null) !== null
            && ($facts['verified_profile']['claimed_evidence']['trust'] ?? 'unknown') === 'high';

        $candidates = [];

        foreach (array_merge([$parsed['top_action'] ?? null], (array) ($parsed['other_actions'] ?? [])) as $index => $rawAction) {
            $action = self::normalizeAction($rawAction, $facts, (int) $index, $claimEvidenceStrong);

            if ($action !== null) {
                $candidates[] = $action;
            }
        }

        $topAction = null;
        $otherActions = [];
        $deferredActions = [];
        $seen = [];

        foreach ($candidates as $action) {
            $issueCode = (string) $action['issue_code'];

            if (in_array($issueCode, $seen, true)) {
                continue;
            }

            if (! GoogleProfileActionRules::isCustomerActionAllowed($issueCode, $facts)) {
                $deferredActions[] = $action + ['deferred_reason' => in_array($issueCode, ['awaiting_review_reply'], true)
                    ? 'other_workflow'
                    : 'internal_data_quality'];
                $seen[] = $issueCode;

                continue;
            }

            $seen[] = $issueCode;

            if ($topAction === null) {
                $topAction = $action;

                continue;
            }

            if (count($otherActions) < self::MAX_OTHER_ACTIONS) {
                $otherActions[] = $action;

                continue;
            }

            $deferredActions[] = $action + ['deferred_reason' => 'lower_priority'];
        }

        $whatIsGood = self::stringList($parsed['what_is_good'] ?? [], 3, 200);

        /*
         * State/action consistency: a profile cannot be "up to date" while
         * still having a fix-first task. A freshness suggestion is optional
         * upkeep, so it becomes the first next action and the state stays
         * up to date; a real fix flips the state to improve.
         */
        if ($state === GoogleProfileManager::STATE_UP_TO_DATE && is_array($topAction)) {
            if (($topAction['priority'] ?? null) === GoogleProfileManager::PRIORITY_KEEP_FRESH) {
                array_unshift($otherActions, $topAction);
                $otherActions = array_slice($otherActions, 0, 1);
                $topAction = null;
            } else {
                $state = GoogleProfileManager::STATE_IMPROVE;
            }
        }

        $warnings = [];

        foreach ((array) ($parsed['warnings'] ?? []) as $warning) {
            $text = is_array($warning) ? ($warning['message'] ?? null) : $warning;

            if (is_string($text) && trim($text) !== '') {
                $warnings[] = [
                    'code' => is_array($warning) ? (string) ($warning['code'] ?? 'ai_warning') : 'ai_warning',
                    'message' => self::limit($text, 300),
                    'tone' => 'info',
                ];
            }
        }

        $actions = array_values(array_filter(array_merge([$topAction], $otherActions), 'is_array'));
        $audit = self::capabilityAudit($parsed, $candidates, $facts);
        $audit['deferred_actions'] = count($deferredActions);
        $audit['customer_actions'] = count($actions);

        /*
         * A plan is valid when it offers a customer action, or when the model
         * did return findings that are simply not customer-facing (an internal
         * data-quality note, or another workflow's work). A response with no
         * usable content at all stays invalid so it can never look like a plan.
         */
        $contractValid = ($topAction !== null
                && (string) ($topAction['title'] ?? '') !== ''
                && (string) ($topAction['recommended_action'] ?? '') !== '')
            || $deferredActions !== []
            || ($state === GoogleProfileManager::STATE_UP_TO_DATE && $candidates !== []);

        return new self(
            contractValid: $contractValid,
            topAction: $topAction,
            otherActions: $otherActions,
            whatIsGood: $whatIsGood,
            warnings: $warnings,
            capabilityAudit: $audit,
            deferredActions: $deferredActions,
            contextSignals: self::buildContextSignals($facts),
            meta: $meta + ['profile_state' => $state],
            failureReason: $contractValid ? null : 'google_profile_manager_incomplete_plan',
        );
    }

    /**
     * Signals that belong to another Greplio workflow (for example reviews
     * awaiting replies). They are context, never customer profile tasks.
     *
     * @return array<int, array<string, mixed>>
     */
    public function contextSignals(): array
    {
        return $this->contextSignals;
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    public static function failed(string $reason, array $meta = []): self
    {
        return new self(
            contractValid: false,
            topAction: null,
            otherActions: [],
            whatIsGood: [],
            warnings: [],
            capabilityAudit: ['requested' => [], 'applied' => [], 'corrected' => 0, 'corrected_codes' => [], 'normalized' => 0, 'normalized_codes' => [], 'unknown_issue_codes' => [], 'ranking_claims' => [], 'claim_overstatements' => [], 'deferred_actions' => 0, 'customer_actions' => 0],
            deferredActions: [],
            contextSignals: [],
            meta: $meta,
            failureReason: $reason,
        );
    }

    private static function normalizeState(mixed $state): string
    {
        $candidate = strtoupper(trim((string) $state));

        return in_array($candidate, GoogleProfileManager::states(), true)
            ? $candidate
            : GoogleProfileManager::STATE_IMPROVE;
    }

    /**
     * @param  array<string, mixed>  $facts
     * @return array<string, mixed>|null
     */
    private static function normalizeAction(mixed $action, array $facts, int $index, bool $claimEvidenceStrong): ?array
    {
        if (! is_array($action)) {
            return null;
        }

        $issueCode = trim((string) ($action['issue_code'] ?? $action['code'] ?? ''));

        if ($issueCode === '') {
            return null;
        }

        $proposedCapability = is_string($action['action_capability'] ?? null)
            ? strtoupper(trim((string) $action['action_capability']))
            : null;
        $priority = strtoupper(trim((string) ($action['priority'] ?? '')));
        $priority = in_array($priority, GoogleProfileManager::priorities(), true)
            ? $priority
            : ($index === 0 ? GoogleProfileManager::PRIORITY_FIX_FIRST : GoogleProfileManager::PRIORITY_IMPROVE);

        return [
            'issue_code' => $issueCode,
            'title' => GoogleProfileActionRules::titleFor(
                $issueCode,
                (string) ($action['title'] ?? ''),
                $claimEvidenceStrong,
            ),
            'why_it_matters' => self::limit((string) ($action['why_it_matters'] ?? ''), 400),
            'recommended_action' => self::limit((string) ($action['recommended_action'] ?? ''), 320),
            'action_type' => GoogleProfileActionRules::actionTypeFor($issueCode, $action['action_type'] ?? null),
            'priority' => $priority,
            'fact_basis' => self::stringList($action['fact_basis'] ?? [], 5, 140),
            'customer_impact' => self::limit((string) ($action['customer_impact'] ?? ''), 220),
            'local_visibility_relevance' => self::nullableLimit($action['local_visibility_relevance'] ?? null, 220),
            'action_capability' => GoogleProfileActionRules::capabilityFor($issueCode, $facts),
            'requested_capability' => $proposedCapability,
            'playbook_section' => GoogleProfileActionRules::sectionFor($issueCode),
        ];
    }

    /**
     * @param  array<string, mixed>  $parsed
     * @param  array<int, array<string, mixed>>  $actions
     * @param  array<string, mixed>  $facts
     * @return array<string, mixed>
     */
    private static function capabilityAudit(array $parsed, array $actions, array $facts): array
    {
        $requested = [];
        $applied = [];
        $correctedCodes = [];
        $normalizedCodes = [];
        $unknown = [];
        $claims = [];
        $claimOverstatements = [];

        foreach ($actions as $action) {
            $capability = (string) $action['action_capability'];
            $requestedCapability = $action['requested_capability'] ?? null;
            $issueCode = (string) $action['issue_code'];

            $applied[$capability] = ($applied[$capability] ?? 0) + 1;

            if (is_string($requestedCapability) && $requestedCapability !== '') {
                $requested[$requestedCapability] = ($requested[$requestedCapability] ?? 0) + 1;

                if ($requestedCapability !== $capability) {
                    /*
                     * Only an over-claim is an unsupported action: the model
                     * said Greplio can do something it cannot. Classifying an
                     * edit as OPEN_GOOGLE instead of NEEDS_CUSTOMER_INFO is a
                     * normalization, not a broken promise.
                     */
                    if ($requestedCapability === GoogleProfileManager::CAPABILITY_GREPLIO_CAN_DO) {
                        $correctedCodes[] = $issueCode;
                    } else {
                        $normalizedCodes[] = $issueCode;
                    }
                }
            }

            if (! GoogleProfileActionRules::isKnownCode($issueCode)) {
                $unknown[] = $issueCode;
            }

            $text = implode(' ', array_filter([
                (string) ($action['title'] ?? ''),
                (string) ($action['why_it_matters'] ?? ''),
                (string) ($action['recommended_action'] ?? ''),
                (string) ($action['customer_impact'] ?? ''),
                (string) ($action['local_visibility_relevance'] ?? ''),
            ]));

            foreach (GoogleProfileActionRules::rankingClaims($text) as $pattern) {
                $claims[] = ['issue_code' => $issueCode, 'pattern' => $pattern];
            }

            foreach (GoogleProfileActionRules::claimOverstatements($text) as $pattern) {
                $claimOverstatements[] = ['issue_code' => $issueCode, 'pattern' => $pattern];
            }
        }

        foreach ((array) (($parsed['warnings'] ?? [])) as $warning) {
            $text = is_array($warning) ? (string) ($warning['message'] ?? '') : (string) $warning;

            foreach (GoogleProfileActionRules::rankingClaims($text) as $pattern) {
                $claims[] = ['issue_code' => 'warning', 'pattern' => $pattern];
            }
        }

        return [
            'requested' => $requested,
            'applied' => $applied,
            'corrected' => count($correctedCodes),
            'corrected_codes' => array_values(array_unique($correctedCodes)),
            'normalized' => count($normalizedCodes),
            'normalized_codes' => array_values(array_unique($normalizedCodes)),
            'unknown_issue_codes' => array_values(array_unique($unknown)),
            'ranking_claims' => $claims,
            'claim_overstatements' => $claimOverstatements,
            'greplio_can_do_destination_verified' => (bool) data_get($facts, 'capabilities.can_publish_google_post', false),
        ];
    }

    /**
     * Signals owned by another Greplio workflow. The Profile Manager shows them
     * as context only, never as a Google Profile task.
     *
     * @param  array<string, mixed>  $facts
     * @return array<int, array<string, mixed>>
     */
    private static function buildContextSignals(array $facts): array
    {
        $signals = [];
        $awaitingReply = (int) data_get($facts, 'review_state.awaiting_reply', 0);

        if ($awaitingReply > 0) {
            $signals[] = [
                'code' => 'reviews_awaiting_reply',
                'workflow' => 'reviews',
                'count' => $awaitingReply,
                'message' => __(':count reviews still need replies.', ['count' => $awaitingReply]),
                'link_intent' => 'open_reviews',
            ];
        }

        return $signals;
    }

    /**
     * @return array<int, string>
     */
    private static function stringList(mixed $value, int $max, int $length): array
    {
        if (! is_array($value)) {
            return [];
        }

        $items = [];

        foreach ($value as $item) {
            if (! is_string($item) || trim($item) === '') {
                continue;
            }

            $items[] = self::limit($item, $length);

            if (count($items) >= $max) {
                break;
            }
        }

        return $items;
    }

    private static function limit(string $value, int $length): string
    {
        $value = trim((string) preg_replace('/\s+/', ' ', $value));

        return mb_strlen($value) > $length ? mb_substr($value, 0, $length) : $value;
    }

    private static function nullableLimit(mixed $value, int $length): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        return self::limit($value, $length);
    }
}
