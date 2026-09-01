<?php

namespace App\Constants;

/**
 * Action->outcome association strength (Step 17A). Factual completeness
 * categories only; never statistical confidence or effectiveness.
 */
class GreplioAssociationStrength
{
    public const INSUFFICIENT_DATA = 'insufficient_data';

    public const TEMPORAL_ASSOCIATION = 'temporal_association';

    public const SUSTAINED_TEMPORAL_ASSOCIATION = 'sustained_temporal_association';
}
