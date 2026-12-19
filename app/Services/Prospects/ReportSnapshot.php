<?php

namespace App\Services\Prospects;

use App\Models\ProspectReport;

/**
 * One frozen analytical revision of a report. The presentation is composed
 * once and stored, so the web page, the PDF and any later visit show the same
 * scores, keywords, wording and capability states even after the code changes.
 * A new revision is made only when the report's analytical data changes.
 */
class ReportSnapshot
{
    public const METADATA_KEY = 'presentation_snapshot';

    /**
     * Bump whenever the composed presentation adds, removes or renames a key.
     * Older cached snapshots are then recomposed instead of being served with
     * missing keys that newer report templates expect.
     */
    public const PRESENTATION_VERSION = 10;

    private const ANALYTICAL_FIELDS = [
        'business_name', 'address', 'category', 'audit_mode', 'business_snapshot', 'profile_snapshot', 'competitor_comparison', 'search_visibility',
        'competitor_intelligence',
        'search_demand', 'search_intelligence', 'business_understanding', 'prepared_work', 'management_plan', 'strengths', 'opportunities',
        'growth_opportunities',
        'summary', 'limitations', 'section_analysis', 'readiness_score',
    ];

    /**
     * @param  \Closure(): array<string, mixed>  $compose
     * @return array<string, mixed>
     */
    public function presentation(ProspectReport $report, \Closure $compose): array
    {
        // Unsaved changes are previewed, never stored as a revision.
        if (! $report->exists || ! in_array($report->status, ['completed', 'completed_partial'], true) || $report->isDirty(self::ANALYTICAL_FIELDS)) {
            return $compose();
        }

        $data = app(IntelligenceVersions::class)->fingerprint([
            ...array_combine(
                self::ANALYTICAL_FIELDS,
                array_map(fn (string $field): mixed => $report->getAttribute($field), self::ANALYTICAL_FIELDS),
            ),
            'presentation_version' => self::PRESENTATION_VERSION,
        ]);
        $stored = (array) data_get($report->source_metadata, self::METADATA_KEY, []);

        if (($stored['data_fingerprint'] ?? null) !== $data) {
            $presentation = $compose();
            $presentation['revision'] = ['id' => substr(hash('sha256', $data.'|'.json_encode($presentation)), 0, 10), 'fixed_on' => now()->format('j F Y')];
            $stored = ['data_fingerprint' => $data, // Compressed: report rows are sorted whole in places.
                'body' => base64_encode((string) gzencode((string) json_encode($presentation, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 9))];
            // Only this column is written; viewing a report changes nothing else.
            $metadata = [...(array) $report->source_metadata, self::METADATA_KEY => $stored];
            ProspectReport::query()->whereKey($report->getKey())->toBase()->update(['source_metadata' => json_encode($metadata)]);
            $report->setRawAttributes([...$report->getAttributes(), 'source_metadata' => json_encode($metadata)]);
            $report->syncOriginalAttribute('source_metadata');
        }

        $body = (string) $stored['body'];
        $presentation = (array) json_decode(str_starts_with($body, '{') ? $body : (string) gzdecode((string) base64_decode($body)), true);
        // Dates describe the stored evidence; only "shown on" follows the clock.
        $presentation['freshness'] = app(ReportEvidence::class)->freshness($report);

        return $presentation;
    }
}
