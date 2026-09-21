<?php

namespace App\Services\Greplio\LocalVisibility;

use App\Constants\GreplioLocalVisibilityCapability;
use App\Constants\GreplioLocalVisibilityConfidence;
use App\Constants\GreplioLocalVisibilityDecision;

/**
 * Step 31C — deterministic validation of the Action Manager output.
 *
 * The model may reason, but it may not invent a target, exceed one customer
 * action, claim that an action changed a Google ranking, or use a number that
 * Greplio did not measure.
 */
class LocalVisibilityActionManagerValidator
{
    public const ACTION_PROFILE_HEALTH = 'PROFILE_HEALTH';

    public const ACTION_CONTENT_IDEA = 'CONTENT_IDEA';

    public const ACTION_REVIEW_REQUEST = 'REVIEW_REQUEST';

    public const ACTION_NONE = 'NONE';

    /** Phrases that assert ranking causation or an invented mechanism. */
    private const FORBIDDEN_PHRASES = [
        'caused your ranking',
        'caused the ranking',
        'will raise your ranking',
        'will improve your ranking',
        'will boost your ranking',
        'will increase your ranking',
        'raise your ranking',
        'boost your ranking',
        'improve your ranking',
        'increase your ranking',
        'guarantee',
        'guaranteed ranking',
        'because they have more reviews',
        'reviews are why',
        'this is why they rank',
        'ranking algorithm',
        'outranks you because',
    ];

    /**
     * @return array<int, string>
     */
    public static function allowedActionTypes(): array
    {
        return [
            self::ACTION_PROFILE_HEALTH,
            self::ACTION_CONTENT_IDEA,
            self::ACTION_REVIEW_REQUEST,
            self::ACTION_NONE,
        ];
    }

    /**
     * @param  array<string, mixed>  $evidence
     * @param  array<string, mixed>  $output
     * @return array{ok: bool, errors: array<int, string>, output: array<string, mixed>, destination: array<string, mixed>}
     */
    public function validate(array $evidence, array $output): array
    {
        $errors = [];
        $experiment = is_array($output['recommended_experiment'] ?? null) ? $output['recommended_experiment'] : [];

        $decision = (string) ($output['decision'] ?? '');
        if (! in_array($decision, GreplioLocalVisibilityDecision::supported(), true)) {
            $errors[] = 'unsupported_decision';
        }

        $capability = (string) ($experiment['capability'] ?? '');
        if (! in_array($capability, GreplioLocalVisibilityCapability::supported(), true)) {
            $errors[] = 'unsupported_capability';
        }

        $actionType = (string) ($experiment['action_type'] ?? '');
        if (! in_array($actionType, self::allowedActionTypes(), true)) {
            $errors[] = 'unsupported_action_type';
        }

        if (! in_array((string) ($output['confidence_state'] ?? ''), GreplioLocalVisibilityConfidence::supported(), true)) {
            $errors[] = 'unsupported_confidence_state';
        }

        if (count((array) ($output['evidence'] ?? [])) > 3) {
            $errors[] = 'too_many_evidence_items';
        }

        /*
         * Step 31C.1 — capability and needs_customer must agree. "Greplio is
         * already handling this" cannot demand a customer approval, and
         * needing the customer cannot be reported as no-action.
         */
        $needsCustomer = (bool) ($output['needs_customer'] ?? false);

        if ($capability === GreplioLocalVisibilityCapability::GREPLIO_ALREADY_HANDLING && $needsCustomer) {
            $errors[] = 'capability_customer_mismatch';
        }

        if ($capability === GreplioLocalVisibilityCapability::NEEDS_CUSTOMER && ! $needsCustomer) {
            $errors[] = 'capability_customer_mismatch';
        }

        if ($capability === GreplioLocalVisibilityCapability::NO_ACTION && $needsCustomer) {
            $errors[] = 'capability_customer_mismatch';
        }

        /* Exactly one action: a second proposal means the model ignored the contract. */
        if (isset($output['additional_experiments'])) {
            $errors[] = 'more_than_one_action';
        }

        $destination = $this->validateDecisionTarget($evidence, $decision, $capability, $actionType, $experiment, $errors);

        foreach ($this->textBlobs($output) as $text) {
            $lower = mb_strtolower($text);
            foreach (self::FORBIDDEN_PHRASES as $phrase) {
                if (str_contains($lower, $phrase)) {
                    $errors[] = 'ranking_causation_language';
                    break 2;
                }
            }
        }

        /* Customer copy must not read like a schema field name. */
        foreach ($this->textBlobs($output) as $text) {
            if (preg_match('/\b[a-z][a-z0-9]*_[a-z0-9_]+\b/', $text) === 1) {
                $errors[] = 'internal_field_wording';
                break;
            }
        }

        $errors = array_merge($errors, $this->unsupportedNumbers($evidence, $output));

        return [
            'ok' => $errors === [],
            'errors' => array_values(array_unique($errors)),
            'output' => $output,
            'destination' => $destination,
        ];
    }

    /**
     * Prerequisite enforcement: every action must point at a real, already
     * existing target in the evidence.
     *
     * @param  array<string, mixed>  $evidence
     * @param  array<string, mixed>  $experiment
     * @param  array<int, string>  $errors
     * @return array<string, mixed>
     */
    private function validateDecisionTarget(
        array $evidence,
        string $decision,
        string $capability,
        string $actionType,
        array $experiment,
        array &$errors,
    ): array {
        $openIssueIds = array_map(
            fn (array $issue): int => (int) $issue['id'],
            (array) ($evidence['profile']['open_issues'] ?? []),
        );

        if ($decision === GreplioLocalVisibilityDecision::NO_ACTION_MONITOR) {
            if ($actionType !== self::ACTION_NONE) {
                $errors[] = 'no_action_with_experiment';
            }

            return ['target' => 'NO_ACTION', 'value' => null];
        }

        if ($decision === GreplioLocalVisibilityDecision::FIX_PROFILE) {
            $issueId = (int) ($experiment['existing_workflow_id'] ?? 0);

            if ($actionType !== self::ACTION_PROFILE_HEALTH
                || $issueId <= 0
                || ! in_array($issueId, $openIssueIds, true)) {
                $errors[] = 'profile_action_without_verified_issue';
            }

            return ['target' => 'PROFILE_HEALTH_ISSUE_ID', 'value' => $issueId > 0 ? $issueId : null];
        }

        if ($decision === GreplioLocalVisibilityDecision::PREPARE_CONTENT) {
            if ($actionType !== self::ACTION_CONTENT_IDEA) {
                $errors[] = 'content_action_without_content_target';
            }

            $topic = (string) ($experiment['existing_workflow_id'] ?: $experiment['title'] ?? '');

            if ($topic === '' || ! $this->topicIsGrounded($evidence, $topic)) {
                $errors[] = 'content_topic_not_grounded';
            }

            if ((bool) ($evidence['content']['similar_idea_already_prepared'] ?? false)) {
                $errors[] = 'content_idea_already_prepared';
            }

            if ($capability !== GreplioLocalVisibilityCapability::GREPLIO_CAN_PREPARE
                && $capability !== GreplioLocalVisibilityCapability::GREPLIO_ALREADY_HANDLING) {
                $errors[] = 'content_action_capability_mismatch';
            }

            return ['target' => 'CONTENT_IDEA_TOPIC', 'value' => $topic];
        }

        if ($decision === GreplioLocalVisibilityDecision::START_REVIEW_GROWTH) {
            if ($actionType !== self::ACTION_REVIEW_REQUEST) {
                $errors[] = 'review_action_without_review_target';
            }

            if (! (bool) ($evidence['reputation']['supported_prominence_gap'] ?? false)) {
                $errors[] = 'review_action_without_supported_gap';
            }

            return ['target' => 'REVIEW_REQUEST_WORKFLOW', 'value' => 'review_requests'];
        }

        if ($decision === GreplioLocalVisibilityDecision::CUSTOMER_INFO_REQUIRED) {
            if ($capability !== GreplioLocalVisibilityCapability::NEEDS_CUSTOMER) {
                $errors[] = 'customer_info_capability_mismatch';
            }

            return ['target' => 'CUSTOMER_INFO', 'value' => null];
        }

        return ['target' => 'NO_ACTION', 'value' => null];
    }

    /**
     * A content topic must be traceable to verified context or a measured
     * search, never invented.
     *
     * @param  array<string, mixed>  $evidence
     */
    private function topicIsGrounded(array $evidence, string $topic): bool
    {
        $haystack = mb_strtolower(implode(' ', array_merge(
            (array) ($evidence['profile']['grounding_terms'] ?? []),
            array_column((array) ($evidence['visibility']['searches'] ?? []), 'term'),
            [(string) ($evidence['location']['name'] ?? ''), (string) ($evidence['location']['city'] ?? '')],
        )));

        $tokens = array_values(array_filter(
            preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($topic)) ?: [],
            fn (string $token): bool => mb_strlen($token) >= 4,
        ));

        if ($tokens === []) {
            return false;
        }

        foreach ($tokens as $token) {
            if (str_contains($haystack, $token)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Every number the model writes must exist in the evidence packet.
     *
     * @param  array<string, mixed>  $evidence
     * @param  array<string, mixed>  $output
     * @return array<int, string>
     */
    private function unsupportedNumbers(array $evidence, array $output): array
    {
        $supported = $this->numbersIn($evidence);
        $errors = [];

        foreach ($this->textBlobs($output) as $text) {
            preg_match_all('/\d+(?:[.,]\d+)?/', $text, $matches);

            foreach ($matches[0] as $raw) {
                $value = (float) str_replace(',', '.', $raw);

                /* Small counts are ordinary prose ("one or two samples"). */
                if ($value <= 3 && ! str_contains($raw, '.') && ! str_contains($raw, ',')) {
                    continue;
                }

                if (! in_array(round($value, 1), $supported, true)) {
                    $errors[] = 'unsupported_number:'.$raw;
                }
            }
        }

        return array_values(array_unique($errors));
    }

    /**
     * @param  array<string, mixed>  $value
     * @return array<int, float>
     */
    private function numbersIn(array $value): array
    {
        $numbers = [];

        array_walk_recursive($value, function (mixed $item) use (&$numbers): void {
            if (is_int($item) || is_float($item)) {
                $numbers[] = round((float) $item, 1);

                return;
            }

            if (is_string($item)) {
                preg_match_all('/\d+(?:[.,]\d+)?/', $item, $matches);
                foreach ($matches[0] as $raw) {
                    $numbers[] = round((float) str_replace(',', '.', $raw), 1);
                }
            }
        });

        return array_values(array_unique($numbers));
    }

    /**
     * @param  array<string, mixed>  $output
     * @return array<int, string>
     */
    private function textBlobs(array $output): array
    {
        $texts = [];

        $walk = function (array $values) use (&$walk, &$texts): void {
            foreach ($values as $key => $item) {
                /* Identifier fields reference existing rows, they are not prose. */
                if (is_string($key) && in_array($key, ['existing_workflow_id', 'id', 'location_id', 'issue_id', 'destination'], true)) {
                    continue;
                }

                if (is_array($item)) {
                    $walk($item);

                    continue;
                }

                if (is_string($item) && trim($item) !== '') {
                    $texts[] = $item;
                }
            }
        };

        $walk($output);

        return $texts;
    }
}
