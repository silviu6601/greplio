<?php

namespace App\Constants;

/**
 * Canonical evidence states for deterministic audit intelligence.
 *
 * This is the single source of truth for how a normalized observation is
 * classified. Producers (provider normalizers, the comprehensive profile audit
 * evidence graph) assign the state; deterministic evaluators must never invent
 * a state from a raw value alone.
 */
enum EvidenceState: string
{
    case OBSERVED = 'observed';
    case CONFIRMED_EMPTY = 'confirmed_empty';
    case EXPLICIT_ZERO = 'explicit_zero';
    case UNKNOWN = 'unknown';
    case RETRIEVAL_FAILED = 'retrieval_failed';
    case UNSUPPORTED = 'unsupported';
    case NOT_APPLICABLE = 'not_applicable';
    case CONTRADICTORY = 'contradictory';
    case NEEDS_OWNER_CONFIRMATION = 'needs_owner_confirmation';

    /**
     * @return array<int, string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
