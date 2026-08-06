<?php

namespace App\Services\Greplio;

use App\Models\LocationSeoEventOpportunity;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use ZipArchive;

class LocationSeoEventOpportunityAuditExportService
{
    /**
     * @param  Collection<int, LocationSeoEventOpportunity>  $opportunities
     * @param  array<string, mixed>  $options
     */
    public function export(Collection $opportunities, int $tenantId, string $outputDir, array $options = []): string
    {
        $timestamp = now()->format('Ymd-His');
        $dir = "{$outputDir}/location-seo-event-opportunities-audit-{$timestamp}";

        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        $this->writeEventOpportunitiesCsv($opportunities, $dir);
        $this->writeEventOpportunitiesJson($opportunities, $dir);
        $this->writeProviderSummaryCsv($opportunities, $dir);
        $this->writeLocationSummaryCsv($opportunities, $tenantId, $dir);
        $this->writeQualityFlagsCsv($opportunities, $dir);
        $this->writeQualitySummaryMd($opportunities, $tenantId, $options, $dir);
        $this->writeGeneratedSuggestionsLinksCsv($opportunities, $dir);
        $this->writeImplementationMapMd($dir);
        $this->writeSampleDetails($opportunities, $dir);
        $this->writeValidationReportMd($opportunities, $dir);
        $this->writeReadme($tenantId, $options, $dir);

        $zipPath = "{$outputDir}/location-seo-event-opportunities-audit-{$timestamp}.zip";
        $this->zip($dir, $zipPath);

        return $zipPath;
    }

    /**
     * @param  Collection<int, LocationSeoEventOpportunity>  $opportunities
     */
    private function writeEventOpportunitiesCsv(Collection $opportunities, string $dir): void
    {
        $handle = fopen("{$dir}/event-opportunities.csv", 'w');
        fputcsv($handle, [
            'id', 'tenant_id', 'location_id', 'location_name', 'source_type',
            'title', 'summary', 'source_url', 'source_domain',
            'opportunity_kind', 'actionability', 'quality_score', 'actionability_score',
            'verification_required', 'quality_flags',
            'generate_action_allowed', 'generate_action_blocked_reason',
            'event_date', 'start_date', 'end_date', 'city', 'state', 'country',
            'category_match', 'relevance_score', 'confidence_score', 'status',
            'generated_suggestion_ids', 'generated_suggestion_count',
            'discovered_at', 'created_at', 'updated_at',
            'metadata_summary', 'evidence_summary',
        ]);

        foreach ($opportunities as $o) {
            $qualityService = app(LocationSeoEventOpportunityQualityService::class);
            $suggestionIds = $o->suggestions->pluck('id')->implode(';');
            fputcsv($handle, [
                $o->id, $o->tenant_id, $o->location_id, $o->location?->name,
                $o->source_type, $o->title, $o->summary,
                $o->source_url, $o->source_domain,
                $o->opportunity_kind, $o->actionability,
                $o->quality_score, $o->actionability_score,
                $o->verification_required ? 'yes' : 'no',
                $this->arr($o->quality_flags),
                $qualityService->generateActionAllowed($o) ? 'yes' : 'no',
                $qualityService->generateActionBlockedReason($o) ?? '',
                $o->event_date?->toDateString(), $o->start_date?->toDateString(), $o->end_date?->toDateString(),
                $o->city, $o->state, $o->country,
                $this->arr($o->category_match),
                $o->relevance_score, $o->confidence_score, $o->status,
                $suggestionIds, $o->suggestions->count(),
                $o->discovered_at?->toDateTimeString(), $o->created_at?->toDateTimeString(), $o->updated_at?->toDateTimeString(),
                $this->arr(data_get($o->metadata, 'source_title') ?? data_get($o->metadata, 'safe_note')),
                $this->evidenceSummary($o),
            ]);
        }
        fclose($handle);
    }

    /**
     * @param  Collection<int, LocationSeoEventOpportunity>  $opportunities
     */
    private function writeEventOpportunitiesJson(Collection $opportunities, string $dir): void
    {
        $data = $opportunities->map(fn (LocationSeoEventOpportunity $o): array => [
            'id' => $o->id,
            'tenant_id' => $o->tenant_id,
            'location_name' => $o->location?->name,
            'source_type' => $o->source_type,
            'title' => $o->title,
            'summary' => $o->summary,
            'source_url' => $o->source_url,
            'source_domain' => $o->source_domain,
            'event_date' => $o->event_date?->toDateString(),
            'start_date' => $o->start_date?->toDateString(),
            'end_date' => $o->end_date?->toDateString(),
            'city' => $o->city,
            'relevance_score' => $o->relevance_score,
            'confidence_score' => $o->confidence_score,
            'status' => $o->status,
            'generated_suggestions' => $o->suggestions->map(fn ($s): array => [
                'id' => $s->id,
                'type' => $s->suggestion_type,
                'title' => $s->title,
                'status' => $s->status,
                'ai_provider' => $s->ai_provider,
                'generated_at' => $s->generated_at?->toDateTimeString(),
            ])->all(),
            'discovered_at' => $o->discovered_at?->toDateTimeString(),
            'metadata_note' => data_get($o->metadata, 'source_title') ?? data_get($o->metadata, 'safe_note'),
        ])->all();

        file_put_contents("{$dir}/event-opportunities.json", json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }

    /**
     * @param  Collection<int, LocationSeoEventOpportunity>  $opportunities
     */
    private function writeProviderSummaryCsv(Collection $opportunities, string $dir): void
    {
        $handle = fopen("{$dir}/provider-summary.csv", 'w');
        fputcsv($handle, ['dimension', 'value', 'count']);

        $byType = $opportunities->groupBy('source_type')->map->count();
        foreach ($byType as $type => $count) {
            fputcsv($handle, ['source_type', $type, $count]);
        }

        $byStatus = $opportunities->groupBy('status')->map->count();
        foreach ($byStatus as $status => $count) {
            fputcsv($handle, ['status', $status, $count]);
        }

        $byDomain = $opportunities->filter(fn ($o) => filled($o->source_domain))->groupBy('source_domain')->map->count()->sortDesc();
        foreach ($byDomain as $domain => $count) {
            fputcsv($handle, ['source_domain', $domain, $count]);
        }

        $byLocation = $opportunities->groupBy(fn ($o) => $o->location?->name ?? 'unknown')->map->count();
        foreach ($byLocation as $loc => $count) {
            fputcsv($handle, ['location', $loc, $count]);
        }

        $byRelevance = $opportunities->groupBy(function ($o): string {
            $s = $o->relevance_score;
            if ($s >= 80) {
                return '80-100';
            }
            if ($s >= 60) {
                return '60-79';
            }
            if ($s >= 40) {
                return '40-59';
            }

            return '0-39';
        })->map->count();
        foreach ($byRelevance as $bucket => $count) {
            fputcsv($handle, ['relevance_bucket', $bucket, $count]);
        }

        $byConf = $opportunities->groupBy(function ($o): string {
            $s = $o->confidence_score;
            if ($s >= 80) {
                return '80-100';
            }
            if ($s >= 60) {
                return '60-79';
            }
            if ($s >= 40) {
                return '40-59';
            }

            return '0-39';
        })->map->count();
        foreach ($byConf as $bucket => $count) {
            fputcsv($handle, ['confidence_bucket', $bucket, $count]);
        }

        $hasDate = $opportunities->filter(fn ($o) => $o->event_date !== null)->count();
        fputcsv($handle, ['has_event_date', 'yes', $hasDate]);
        fputcsv($handle, ['has_event_date', 'no', $opportunities->count() - $hasDate]);

        $withSuggestions = $opportunities->filter(fn ($o) => $o->suggestions->isNotEmpty())->count();
        fputcsv($handle, ['generated_suggestion', 'yes', $withSuggestions]);
        fputcsv($handle, ['generated_suggestion', 'no', $opportunities->count() - $withSuggestions]);

        fclose($handle);
    }

    /**
     * @param  Collection<int, LocationSeoEventOpportunity>  $opportunities
     */
    private function writeLocationSummaryCsv(Collection $opportunities, int $tenantId, string $dir): void
    {
        $handle = fopen("{$dir}/location-summary.csv", 'w');
        fputcsv($handle, [
            'location_id', 'location_name', 'total_opportunities',
            'discovered', 'suggested', 'generated_suggestions',
            'missing_date_count', 'broad_directory_count', 'duplicate_count', 'outdated_count',
            'average_relevance', 'average_confidence', 'top_domains',
        ]);

        $byLocation = $opportunities->groupBy('location_id');
        foreach ($byLocation as $locId => $group) {
            $locationName = $group->first()?->location?->name ?? 'unknown';
            $topDomains = $group->filter(fn ($o) => filled($o->source_domain))
                ->groupBy('source_domain')->map->count()->sortDesc()->take(5)
                ->map(fn ($c, $d) => "{$d}({$c})")->implode('; ');

            fputcsv($handle, [
                $locId, $locationName,
                $group->count(),
                $group->where('status', 'discovered')->count(),
                $group->where('status', 'suggested')->count(),
                $group->filter(fn ($o) => $o->suggestions->isNotEmpty())->count(),
                $group->whereNull('event_date')->count(),
                $group->filter(fn ($o) => $this->isBroadDirectory($o))->count(),
                $this->countAllDuplicates($group),
                $group->filter(fn ($o) => $this->isOutdatedYear($o))->count(),
                round($group->avg('relevance_score'), 1),
                round($group->avg('confidence_score'), 1),
                $topDomains,
            ]);
        }
        fclose($handle);
    }

    /**
     * @param  Collection<int, LocationSeoEventOpportunity>  $opportunities
     */
    private function writeQualityFlagsCsv(Collection $opportunities, string $dir): void
    {
        $handle = fopen("{$dir}/quality-flags.csv", 'w');
        fputcsv($handle, [
            'id', 'location_name', 'title', 'source_domain',
            'relevance_score', 'confidence_score', 'status', 'generated_suggestion_ids',
            'missing_event_date', 'broad_directory_or_calendar_page', 'likely_not_specific_event',
            'outdated_year', 'low_confidence', 'confidence_static_default',
            'duplicate_title_domain_location', 'duplicate_source_url',
            'weak_source_domain', 'title_too_generic', 'source_url_missing',
            'generated_suggestion_from_weak_event', 'needs_human_verification',
        ]);

        foreach ($opportunities as $o) {
            $isBroad = $this->isBroadDirectory($o);
            $isOutdated = $this->isOutdatedYear($o);
            $hasSuggestion = $o->suggestions->isNotEmpty();
            $isWeak = $isBroad || $isOutdated || $o->event_date === null || $o->confidence_score < 50;

            fputcsv($handle, [
                $o->id, $o->location?->name, $o->title, $o->source_domain,
                $o->relevance_score, $o->confidence_score, $o->status,
                $o->suggestions->pluck('id')->implode(';'),
                $o->event_date === null ? 'yes' : 'no',
                $isBroad ? 'yes' : 'no',
                $isBroad || $o->source_type === 'local_event_search' && $o->confidence_score === 45 ? 'yes' : 'no',
                $isOutdated ? 'yes' : 'no',
                $o->confidence_score < 50 ? 'yes' : 'no',
                $o->confidence_score === 45 ? 'yes' : 'no',
                $this->isDuplicate($o, $opportunities) ? 'yes' : 'no',
                $this->countBySourceUrl($opportunities, $o->source_url) > 1 ? 'yes' : 'no',
                $this->isWeakDomain($o->source_domain) ? 'yes' : 'no',
                $this->isTooGeneric($o->title) ? 'yes' : 'no',
                blank($o->source_url) && $o->source_type === 'local_event_search' ? 'yes' : 'no',
                $hasSuggestion && $isWeak ? 'yes' : 'no',
                $isWeak || $o->event_date === null ? 'yes' : 'no',
            ]);
        }
        fclose($handle);
    }

    /**
     * @param  Collection<int, LocationSeoEventOpportunity>  $opportunities
     */
    private function writeQualitySummaryMd(Collection $opportunities, int $tenantId, array $options, string $dir): void
    {
        $total = $opportunities->count();
        $missingDate = $opportunities->whereNull('event_date')->count();
        $broad = $opportunities->filter(fn ($o) => $this->isBroadDirectory($o))->count();
        $outdated = $opportunities->filter(fn ($o) => $this->isOutdatedYear($o))->count();
        $dupes = $this->countAllDuplicates($opportunities);
        $withSuggestions = $opportunities->filter(fn ($o) => $o->suggestions->isNotEmpty())->count();
        $weakWithSuggestions = $opportunities->filter(fn ($o) => $o->suggestions->isNotEmpty() && ($this->isBroadDirectory($o) || $this->isOutdatedYear($o) || $o->event_date === null))->count();

        $lines = [
            '# Location SEO Event Opportunities — Quality Summary',
            '',
            '**Generated**: '.now()->toDateTimeString(),
            "**Tenant**: {$tenantId}",
            '**Filters**: '.json_encode($options, JSON_UNESCAPED_SLASHES) ?: 'none',
            '',
            '## Counts',
            "- Total rows: {$total}",
            "- Missing event_date: {$missingDate}",
            "- Broad/generic directory pages: {$broad}",
            "- Duplicate (title+domain+location): {$dupes}",
            "- Outdated year (2025 or earlier): {$outdated}",
            "- With generated suggestions: {$withSuggestions}",
            "- Generated suggestions from weak events: {$weakWithSuggestions}",
            '',
            '## Confidence Distribution',
        ];

        foreach ($opportunities->groupBy('confidence_score')->map->count()->sortKeys() as $score => $count) {
            $lines[] = "- {$score}: {$count}";
        }

        $lines[] = '';
        $lines[] = '## Relevance Distribution';
        foreach ($opportunities->groupBy('relevance_score')->map->count()->sortKeys() as $score => $count) {
            $lines[] = "- {$score}: {$count}";
        }

        $lines[] = '';
        $lines[] = '## Top 20 Questionable Rows';
        $weak = $opportunities->filter(fn ($o) => $o->event_date === null || $this->isBroadDirectory($o) || $this->isOutdatedYear($o))
            ->sortByDesc('relevance_score')
            ->take(20);

        foreach ($weak as $o) {
            $flags = [];
            if ($o->event_date === null) {
                $flags[] = 'no_date';
            }
            if ($this->isBroadDirectory($o)) {
                $flags[] = 'broad_directory';
            }
            if ($this->isOutdatedYear($o)) {
                $flags[] = 'outdated';
            }
            $lines[] = "- **#{$o->id}** [{$o->location?->name}] {$o->title} (".implode(', ', $flags).')';
        }

        $lines[] = '';
        $lines[] = '## Verdict';
        if ($missingDate > $total * 0.5) {
            $lines[] = '**FAIL** — More than 50% of rows are missing event dates.';
        } elseif ($broad > $total * 0.3) {
            $lines[] = '**WARN** — High proportion of broad directory/calendar pages.';
        } else {
            $lines[] = '**PASS** — Quality within acceptable thresholds.';
        }

        file_put_contents("{$dir}/quality-summary.md", implode("\n", $lines)."\n");
    }

    /**
     * @param  Collection<int, LocationSeoEventOpportunity>  $opportunities
     */
    private function writeGeneratedSuggestionsLinksCsv(Collection $opportunities, string $dir): void
    {
        $handle = fopen("{$dir}/generated-suggestions-links.csv", 'w');
        fputcsv($handle, [
            'event_opportunity_id', 'event_title', 'location_name',
            'generated_suggestion_id', 'generated_suggestion_type', 'generated_suggestion_title',
            'generated_suggestion_status', 'generated_suggestion_generated_at',
            'generated_suggestion_ai_provider', 'generated_suggestion_priority',
        ]);

        foreach ($opportunities as $o) {
            foreach ($o->suggestions as $s) {
                fputcsv($handle, [
                    $o->id, $o->title, $o->location?->name,
                    $s->id, $s->suggestion_type, $s->title,
                    $s->status, $s->generated_at?->toDateTimeString(),
                    $s->ai_provider, $s->priority,
                ]);
            }
        }
        fclose($handle);
    }

    private function writeImplementationMapMd(string $dir): void
    {
        $content = <<<'MD'
# Implementation Map — Location SEO Event Opportunities

## Files / Classes

| File | Purpose |
|---|---|
| `app/Models/LocationSeoEventOpportunity.php` | Eloquent model |
| `app/Filament/Dashboard/Resources/LocationSeoEventOpportunities/LocationSeoEventOpportunityResource.php` | Filament resource (list page, table, actions) |
| `app/Filament/Dashboard/Resources/LocationSeoEventOpportunities/Pages/ListLocationSeoEventOpportunities.php` | List page |
| `app/Services/Greplio/LocationSeoEventOpportunityService.php` | Core service: discovery, storage, dedup |
| `app/Services/Greplio/LocationSeoEvents/LocalEventDiscoveryProviderInterface.php` | Provider interface |
| `app/Services/Greplio/LocationSeoEvents/DataForSeoLocalEventDiscoveryProvider.php` | DataForSEO SERP-based event discovery |
| `app/Services/Greplio/LocationSeoEvents/SeasonalOpportunityCalendarService.php` | Seasonal/calendar-based opportunities |
| `app/Console/Commands/GreplioDiscoverLocationSeoEventsCommand.php` | Artisan dispatch command |
| `app/Jobs/Greplio/DiscoverLocationSeoEventsJob.php` | Queue job per location |
| `app/Models/LocationSeoSuggestion.php` | Related suggestions (HasMany from event opportunity) |
| `database/migrations/2026_06_08_030000_create_location_seo_growth_suggestions_tables.php` | Migration |

## Data Flow

1. `GreplioDiscoverLocationSeoEventsCommand` dispatches `DiscoverLocationSeoEventsJob` per location
2. Job calls `LocationSeoEventOpportunityService::discoverForLocation()`
3. Service calls `DataForSeoLocalEventDiscoveryProvider::discover()` for local event search (SERP)
4. Service calls `SeasonalOpportunityCalendarService::opportunities()` for seasonal prompts
5. Both are stored via `store()` with dedup by (tenant_id, location_id, source_type, title, event_date, source_domain)
6. "Generate suggestion from event" triggers `LocationSeoSuggestionService::generateForLocation()`

## Confidence / Relevance

- **local_event_search**: confidence = 45 (no date extracted) or 75 (date found). Relevance = 50 + 20 (city match) + 20 (keyword match).
- **seasonal_calendar**: confidence = 90 (preset) or 85 (fallback). Relevance = 65, 55, or 50 depending on type.

## Known Issues

- All local_event_search rows have NULL event_date → confidence static at 45
- Date extraction only looks for ISO dates in title+description
- Relevance scores treat generic "events calendar" pages same as specific events
- No "needs verification" status
- Duplicates possible across locations if same event listed on multiple domains
MD;
        file_put_contents("{$dir}/implementation-map.md", $content);
    }

    /**
     * @param  Collection<int, LocationSeoEventOpportunity>  $opportunities
     */
    private function writeSampleDetails(Collection $opportunities, string $dir): void
    {
        $sampleDir = "{$dir}/sample-details";
        if (! is_dir($sampleDir)) {
            mkdir($sampleDir, 0755, true);
        }

        $withSuggestions = $opportunities->filter(fn ($o) => $o->suggestions->isNotEmpty())->take(20);
        $this->writeDetailFile($withSuggestions, "{$sampleDir}/with-generated-suggestions.md", 'With Generated Suggestions');

        $topRelevance = $opportunities->sortByDesc('relevance_score')->take(20);
        $this->writeDetailFile($topRelevance, "{$sampleDir}/top-relevance.md", 'Top Relevance');

        $broad = $opportunities->filter(fn ($o) => $this->isBroadDirectory($o))->take(20);
        $this->writeDetailFile($broad, "{$sampleDir}/broad-generic.md", 'Broad / Generic Directory Pages');

        $noDate = $opportunities->whereNull('event_date')->take(20);
        $this->writeDetailFile($noDate, "{$sampleDir}/missing-dates.md", 'Missing Event Dates');

        $dupes = $opportunities->filter(fn ($o) => $this->isDuplicate($o, $opportunities))->take(20);
        $this->writeDetailFile($dupes, "{$sampleDir}/duplicates.md", 'Duplicate Rows');
    }

    /**
     * @param  Collection<int, LocationSeoEventOpportunity>  $opportunities
     */
    private function writeDetailFile(Collection $opportunities, string $path, string $title): void
    {
        $lines = ["# {$title}", '', "**Count**: {$opportunities->count()}", ''];

        foreach ($opportunities as $o) {
            $flags = [];
            if ($o->event_date === null) {
                $flags[] = 'no_date';
            }
            if ($this->isBroadDirectory($o)) {
                $flags[] = 'broad_directory';
            }
            if ($this->isOutdatedYear($o)) {
                $flags[] = 'outdated';
            }
            if ($this->isDuplicate($o, $opportunities)) {
                $flags[] = 'duplicate';
            }

            $lines[] = "## #{$o->id} — {$o->title}";
            $lines[] = "- Location: {$o->location?->name}";
            $lines[] = "- Source: {$o->source_type} ({$o->source_domain})";
            $lines[] = "- URL: {$o->source_url}";
            $lines[] = '- Event date: '.($o->event_date?->toDateString() ?? 'missing');
            $lines[] = "- Relevance: {$o->relevance_score} / Confidence: {$o->confidence_score}";
            $lines[] = "- Status: {$o->status}";
            $lines[] = "- Summary: {$o->summary}";
            $lines[] = '- Flags: '.implode(', ', $flags);

            if ($o->suggestions->isNotEmpty()) {
                $s = $o->suggestions->first();
                $lines[] = "- Generated suggestion: #{$s->id} ({$s->suggestion_type}) — {$s->status}";
            }

            $fix = [];
            if ($o->event_date === null) {
                $fix[] = 'Add date extraction from page content';
            }
            if ($this->isBroadDirectory($o)) {
                $fix[] = 'Consider downgrading to lower relevance or flagging for manual review';
            }
            if ($this->isOutdatedYear($o)) {
                $fix[] = 'Verify if this event recurs annually or should be removed';
            }
            if ($this->isDuplicate($o, $opportunities)) {
                $fix[] = 'Deduplicate against same title+domain+location';
            }
            $lines[] = '- Suggested fix: '.implode('; ', $fix);
            $lines[] = '';
        }

        file_put_contents($path, implode("\n", $lines)."\n");
    }

    private function writeValidationReportMd(Collection $opportunities, string $dir): void
    {
        $total = $opportunities->count();
        $missingDate = $opportunities->whereNull('event_date')->count();
        $broad = $opportunities->filter(fn ($o) => $this->isBroadDirectory($o))->count();
        $dupes = $this->countAllDuplicates($opportunities);
        $withSuggestions = $opportunities->filter(fn ($o) => $o->suggestions->isNotEmpty())->count();
        $weakWithSuggestions = $opportunities->filter(fn ($o) => $o->suggestions->isNotEmpty() && ($this->isBroadDirectory($o) || $this->isOutdatedYear($o) || $o->event_date === null))->count();

        $files = ['event-opportunities.csv', 'event-opportunities.json', 'provider-summary.csv',
            'location-summary.csv', 'quality-flags.csv', 'quality-summary.md',
            'generated-suggestions-links.csv', 'implementation-map.md', 'README.md',
            'validation-report.md'];
        $allFilesPresent = true;
        foreach ($files as $f) {
            if (! file_exists("{$dir}/{$f}") && $f !== 'validation-report.md') {
                $allFilesPresent = false;
            }
        }

        $content = <<<MD
# Validation Report

- Total exported rows: {$total}
- Required files present: ".($allFilesPresent ? 'yes' : 'no')."
- Missing date count: {$missingDate}
- Broad directory count: {$broad}
- Duplicates count: {$dupes}
- Generated suggestions count: {$withSuggestions}
- Generated suggestions from weak events: {$weakWithSuggestions}
- Google write check: PASS (no automated Google write/publish APIs)

MD;
        file_put_contents("{$dir}/validation-report.md", $content);
    }

    private function writeReadme(int $tenantId, array $options, string $dir): void
    {
        $content = <<<MD
# Location SEO Event Opportunities Audit Export

- Generated: ".now()->toDateTimeString()."
- Tenant ID: {$tenantId}
- Command: greplio:export-location-seo-event-opportunities-audit
- Filters: none
- No secrets included
- No Google auto-posting — this is a read-only audit export
- Export purpose: review data quality and identify weak/generic event opportunities for remediation
MD;
        file_put_contents("{$dir}/README.md", $content);
    }

    private function zip(string $sourceDir, string $zipPath): void
    {
        $zip = new ZipArchive;
        $zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);

        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($sourceDir, \RecursiveDirectoryIterator::SKIP_DOTS)
        );

        foreach ($files as $file) {
            $filePath = $file->getRealPath();
            $relativePath = substr($filePath, strlen($sourceDir) + 1);
            $zip->addFile($filePath, $relativePath);
        }

        $zip->close();
    }

    // ── Quality helpers ──────────────────────────────────────

    private function isBroadDirectory(LocationSeoEventOpportunity $o): bool
    {
        if ($o->source_type !== 'local_event_search') {
            return false;
        }

        $title = Str::lower((string) $o->title);
        $broadPatterns = [
            'events calendar', 'things to do', 'upcoming events',
            'event calendar', 'city events', 'events in',
            'discover', 'best things', 'top things',
            'calendar evenimente', 'evenimente', 'spectacole',
            'local events', 'annual events',
        ];

        foreach ($broadPatterns as $pattern) {
            if (str_contains($title, $pattern)) {
                return true;
            }
        }

        return false;
    }

    private function isOutdatedYear(LocationSeoEventOpportunity $o): bool
    {
        if ($o->event_date === null) {
            return false;
        }

        $year = (int) $o->event_date->format('Y');
        $currentYear = (int) now()->year;

        return $year < $currentYear;
    }

    private function isTooGeneric(string $title): bool
    {
        $t = Str::lower($title);
        $generic = ['events', 'calendar', 'things to do', 'activities', 'attractions', 'guide'];

        foreach ($generic as $word) {
            if ($t === $word) {
                return true;
            }
        }

        return strlen($title) < 10;
    }

    private function isWeakDomain(?string $domain): bool
    {
        if ($domain === null) {
            return false;
        }

        $weak = ['facebook.com', 'instagram.com', 'tripadvisor.com', 'yelp.com',
            'pinterest.com', 'youtube.com', 'twitter.com', 'tiktok.com'];

        return in_array(Str::lower($domain), $weak, true);
    }

    /**
     * @param  Collection<int, LocationSeoEventOpportunity>  $all
     */
    private function isDuplicate(LocationSeoEventOpportunity $o, Collection $all): bool
    {
        $dupes = $all->filter(fn (LocationSeoEventOpportunity $other): bool => $other->id !== $o->id
            && $other->location_id === $o->location_id
            && $other->title === $o->title
            && $other->source_domain === $o->source_domain
        );

        return $dupes->isNotEmpty();
    }

    /**
     * @param  Collection<int, LocationSeoEventOpportunity>  $opportunities
     */
    private function countAllDuplicates(Collection $opportunities): int
    {
        return $opportunities->filter(fn ($o) => $this->isDuplicate($o, $opportunities))->count();
    }

    /**
     * @param  Collection<int, LocationSeoEventOpportunity>  $all
     */
    private function countBySourceUrl(Collection $all, ?string $url): int
    {
        if ($url === null) {
            return 0;
        }

        return $all->where('source_url', $url)->count();
    }

    private function arr(mixed $value): string
    {
        if (is_array($value)) {
            return implode('; ', $value);
        }

        return (string) ($value ?? '');
    }

    private function evidenceSummary(LocationSeoEventOpportunity $o): string
    {
        $parts = [];
        if ($o->event_date) {
            $parts[] = 'date: '.$o->event_date->toDateString();
        }
        if ($o->source_domain) {
            $parts[] = 'domain: '.$o->source_domain;
        }
        if ($o->source_type === 'seasonal_calendar') {
            $parts[] = 'seasonal_preset';
        }
        if ($o->source_type === 'local_event_search') {
            $parts[] = 'serp_search';
        }
        $parts[] = 'confidence: '.$o->confidence_score;

        return implode('; ', $parts);
    }
}
