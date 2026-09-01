<?php

namespace App\Constants;

/**
 * Deterministic longitudinal outcome states (Step 17A). No magic score.
 */
class GreplioOutcomeState
{
    public const IMPROVING = 'improving';

    public const SUSTAINED_IMPROVEMENT = 'sustained_improvement';

    public const NO_MEASURABLE_CHANGE = 'no_measurable_change';

    public const WORSENING = 'worsening';

    public const SUSTAINED_WORSENING = 'sustained_worsening';

    public const RECOVERED = 'recovered';

    public const RELAPSED = 'relapsed';

    public const RESOLVED_AND_STABLE = 'resolved_and_stable';

    public const RESOLVED_THEN_REOPENED = 'resolved_then_reopened';

    public const TEMPORARY_IMPROVEMENT = 'temporary_improvement';

    public const NEVER_IMPROVED = 'never_improved';

    public const INSUFFICIENT_DATA = 'insufficient_data';
}
