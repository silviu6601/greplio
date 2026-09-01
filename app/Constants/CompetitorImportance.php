<?php

namespace App\Constants;

/**
 * Deterministic competitor importance classes (Step 15A). No magic score.
 */
class CompetitorImportance
{
    public const PRIMARY_COMPETITOR = 'primary_competitor';

    public const RECURRING_COMPETITOR = 'recurring_competitor';

    public const QUERY_SPECIFIC_COMPETITOR = 'query_specific_competitor';

    public const OCCASIONAL_COMPETITOR = 'occasional_competitor';
}
