<?php

namespace App\Services\Greplio\ContentIdeas;

use App\Models\LocationSeoSuggestion;

/**
 * Step 34B — the resolved prepared-work state of one content opportunity.
 *
 * "Prepared" is never inferred from an ID alone: it needs a real, usable,
 * still-awaiting-a-human Google Post draft for the same tenant and location.
 */
class ContentOpportunityPreparedState
{
    public const STATE_READY_FOR_YOU = 'ready_for_you';

    public const STATE_WORTH_PREPARING = 'worth_preparing';

    public const STATE_MONITORING = 'monitoring';

    /**
     * The topic is already finished or thrown away: it must not be proposed
     * again. Internal only — it is reported to the customer as MONITORING.
     */
    public const STATE_HANDLED = 'handled';

    public function __construct(
        public readonly string $state,
        public readonly bool $usable,
        public readonly ?LocationSeoSuggestion $post = null,
        public readonly ?int $linkedPostId = null,
        public readonly string $reason = '',
    ) {}

    public function isReadyForYou(): bool
    {
        return $this->state === self::STATE_READY_FOR_YOU;
    }

    public function isHandled(): bool
    {
        return $this->state === self::STATE_HANDLED;
    }

    public static function ready(LocationSeoSuggestion $post, string $reason = 'usable_draft_awaiting_review'): self
    {
        return new self(self::STATE_READY_FOR_YOU, true, $post, (int) $post->getKey(), $reason);
    }

    public static function worthPreparing(?int $linkedPostId = null, string $reason = 'no_valid_prepared_draft'): self
    {
        return new self(self::STATE_WORTH_PREPARING, false, null, $linkedPostId, $reason);
    }

    public static function monitoring(string $reason = 'no_supported_opportunity'): self
    {
        return new self(self::STATE_MONITORING, false, null, null, $reason);
    }

    public static function handled(?LocationSeoSuggestion $post, string $reason = 'already_published_or_archived'): self
    {
        return new self(self::STATE_HANDLED, false, $post, $post === null ? null : (int) $post->getKey(), $reason);
    }

    /**
     * Customer-visible label; never exposes internal wording.
     *
     * @return array{state: string, badge: string, action: string}
     */
    public function customerLabel(): array
    {
        return match ($this->state) {
            self::STATE_READY_FOR_YOU => [
                'state' => self::STATE_READY_FOR_YOU,
                'badge' => __('Draft ready'),
                'action' => __('Review draft'),
            ],
            self::STATE_WORTH_PREPARING => [
                'state' => self::STATE_WORTH_PREPARING,
                'badge' => __('Idea ready'),
                'action' => __('Prepare post'),
            ],
            default => [
                'state' => self::STATE_MONITORING,
                'badge' => __('Nothing to post'),
                'action' => __('Nothing to do'),
            ],
        };
    }
}
