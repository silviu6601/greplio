<?php

namespace App\Constants;

/**
 * Step 42 — the canonical customer attention vocabulary. These four values are
 * the same states the Dashboard briefing already uses; Step 42 never invents a
 * second priority system.
 */
class ManagerAttentionState
{
    public const NEEDS_YOU = 'needs_you';

    public const READY_FOR_YOU = 'ready_for_you';

    public const MONITORING = 'watching';

    public const HANDLED = 'handled';
}
