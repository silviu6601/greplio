<?php

namespace App\Constants;

/**
 * Durable Content Manager work item statuses (Step 3D.1).
 *
 * Outcome classes distinguish customer truth from provider truth so the
 * scheduler can apply deterministic cooldowns without a generic workflow
 * engine. Failure statuses keep next_attempt_at set until the item is
 * resolved, superseded, or suppressed.
 */
class GoogleContentManagerWorkItemStatus
{
    public const RUNNING = 'running';

    public const SUCCESS = 'success';

    public const PARTIAL_SUCCESS_COPY_ONLY = 'partial_success_copy_only';

    public const ALREADY_COVERED = 'already_covered';

    public const NO_SAFE_CONTENT = 'no_safe_content';

    public const INSUFFICIENT_GROUNDING = 'insufficient_grounding';

    public const VALIDATION_FAILED = 'validation_failed';

    public const TRANSIENT_PROVIDER = 'transient_provider';

    public const CONFIGURATION = 'configuration';

    public const STORAGE_FAILURE = 'storage_failure';

    public const POST_STATE_CHANGED = 'post_state_changed';

    public const SUPPRESSED = 'suppressed';

    public const SUPERSEDED = 'superseded';

    /**
     * Terminal "done" statuses: no further automatic work is expected.
     *
     * @return array<int, string>
     */
    public static function resolvedStatuses(): array
    {
        return [
            self::SUCCESS,
            self::ALREADY_COVERED,
            self::POST_STATE_CHANGED,
            self::SUPPRESSED,
            self::SUPERSEDED,
        ];
    }

    /**
     * Statuses that still owe automatic work (open failure memory).
     *
     * @return array<int, string>
     */
    public static function openFailureStatuses(): array
    {
        return [
            self::NO_SAFE_CONTENT,
            self::INSUFFICIENT_GROUNDING,
            self::VALIDATION_FAILED,
            self::TRANSIENT_PROVIDER,
            self::CONFIGURATION,
            self::STORAGE_FAILURE,
            self::PARTIAL_SUCCESS_COPY_ONLY,
        ];
    }
}
