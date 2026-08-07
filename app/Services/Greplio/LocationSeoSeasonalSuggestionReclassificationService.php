<?php

namespace App\Services\Greplio;

use App\Models\LocationSeoSuggestion;

class LocationSeoSeasonalSuggestionReclassificationService
{
    public function reclassify(int $tenantId, bool $dryRun = false): array
    {
        $svc = app(LocationSeoSeasonalSuitabilityService::class);
        $suggestions = LocationSeoSuggestion::query()
            ->where('tenant_id', $tenantId)
            ->where('suggestion_type', 'seasonal_content')
            ->get();

        $stats = [
            'scanned' => $suggestions->count(),
            'updated' => 0,
            'unchanged' => 0,
            'marked_not_suitable' => 0,
            'skipped_human_edited' => 0,
            'dry_run' => $dryRun,
        ];

        foreach ($suggestions as $s) {
            $result = $svc->evaluate($s);
            $flags = $s->content_quality_flags ?? [];

            if ($result['status'] === LocationSeoSeasonalSuitabilityService::NOT_SUITABLE) {
                if (! in_array('not_suitable_for_bar_pub', $flags)) {
                    $flags[] = 'not_suitable_for_bar_pub';
                    $flags[] = 'seasonal_mismatch';
                    if (! $dryRun) {
                        $s->update(['content_quality_flags' => $flags]);
                    }
                    $stats['updated']++;
                    $stats['marked_not_suitable']++;
                } else {
                    $stats['unchanged']++;
                }
            } else {
                $stats['unchanged']++;
            }
        }

        return $stats;
    }
}
