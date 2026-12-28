<?php

namespace App\Services\ContinuousIntelligence;

use App\Models\ProspectReport;

/** Renews one planned item. Tests bind a deterministic provider; nothing else buys evidence. */
interface EvidenceProvider
{
    /**
     * @param  array<string, mixed>  $item  one entry of the collection plan
     * @param  array<string, mixed>  $observation
     * @return array<string, mixed> the observation with that item renewed
     */
    public function collect(ProspectReport $report, array $item, array $observation): array;
}
