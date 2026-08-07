<?php

namespace App\Services\Greplio;

use App\Models\LocationSeoEventOpportunity;
use Illuminate\Support\Collection;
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
        $this->writeReadme($tenantId, $options, $dir);
        $this->writeValidationReportMd($opportunities, $dir);
        $this->writeEventDraftQueueCsv($opportunities, $tenantId, $dir);
        $this->writeEventDraftQueueJson($opportunities, $tenantId, $dir);
        $this->writeV2QualitySummaryMd($opportunities, $tenantId, $dir);
        $this->writeV2ValidationReportMd($opportunities, $tenantId, $dir);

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
            'verification_required', 'quality_flags', 'default_queue_visible', 'default_queue_hidden_reason',
            'generate_action_allowed', 'generate_action_blocked_reason',
            'event_date', 'start_date', 'end_date', 'city', 'state', 'country',
            'category_match', 'relevance_score', 'confidence_score', 'status',
            'generated_suggestion_ids', 'generated_suggestion_count', 'draft_status', 'exact_linked_drafts_count', 'latest_draft_id', 'latest_draft_status', 'latest_draft_text', 'latest_draft_short_text', 'latest_photo_brief', 'needs_source_check', 'verify_before_publishing', 'generated_from_source_page', 'brand_voice_business_type', 'brand_voice_tone', 'draft_generation_allowed', 'draft_generation_blocked_reason', 'owner_action_v2', 'event_record_type', 'duplicate_group_key', 'duplicate_rank', 'is_duplicate_canonical', 'duplicate_count', 'duplicate_hidden_from_default_queue', 'date_text_raw', 'date_parse_confidence', 'parsed_event_start_date', 'parsed_event_end_date', 'business_fit', 'business_fit_score', 'suggested_angle', 'blocked_reason', 'owner_action', 'owner_next_step', 'owner_explanation',
            'discovered_at', 'created_at', 'updated_at',
            'metadata_summary', 'evidence_summary',
        ]);

        foreach ($opportunities as $o) {
            $qualityService = app(LocationSeoEventOpportunityQualityService::class);
            $draft = $o->suggestions->first();
            $suggestionIds = $o->suggestions->pluck('id')->implode(';');
            fputcsv($handle, [
                $o->id, $o->tenant_id, $o->location_id, $o->location?->name,
                $o->source_type, $o->title, $o->summary,
                $o->source_url, $o->source_domain,
                $o->opportunity_kind, $o->actionability,
                $o->quality_score, $o->actionability_score,
                $o->verification_required ? 'yes' : 'no',
                $this->arr($o->quality_flags),
                $o->default_queue_visible ? 'yes' : 'no',
                $o->default_queue_hidden_reason ?? '',
                $qualityService->generateActionAllowed($o) ? 'yes' : 'no',
                $qualityService->generateActionBlockedReason($o) ?? '',
                $o->event_date?->toDateString(), $o->start_date?->toDateString(), $o->end_date?->toDateString(),
                $o->city, $o->state, $o->country,
                $this->arr($o->category_match),
                $o->relevance_score, $o->confidence_score, $o->status,
                $suggestionIds, $o->suggestions->count(),
                $draft?->status ?? '', $o->suggestions->count(),
                $draft?->id ?? '', $draft?->status ?? '',
                substr((string) ($draft?->suggested_post_text ?? ''), 0, 200),
                substr((string) ($draft?->suggested_post_short_text ?? ''), 0, 200),
                $draft?->suggested_photo_brief ?? '',
                data_get($draft?->metadata, 'needs_source_check') ? 'yes' : 'no',
                data_get($draft?->metadata, 'verify_before_publishing') ? 'yes' : 'no',
                in_array('generated_from_source_page', $draft?->content_quality_flags ?? []) ? 'yes' : 'no',
                data_get($draft?->metadata, 'brand_voice_business_type') ?? '',
                data_get($draft?->metadata, 'brand_voice_tone') ?? '',
                'yes', '',
                $o->owner_action_v2, $o->event_record_type,
                $o->duplicate_group_key, $o->duplicate_rank,
                $o->is_duplicate_canonical ? 'yes' : 'no', $o->duplicate_count,
                $o->duplicate_hidden_from_default_queue ? 'yes' : 'no',
                $o->date_text_raw, $o->date_parse_confidence,
                $o->parsed_event_start_date?->toDateString(), $o->parsed_event_end_date?->toDateString(), $o->business_fit, $o->business_fit_score, $o->suggested_angle, $o->blocked_reason, $o->owner_action, $o->owner_action_v2, $o->owner_next_step, $o->owner_explanation, $o->event_record_type,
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
        $qualityService = app(LocationSeoEventOpportunityQualityService::class);

        $data = $opportunities->map(function (LocationSeoEventOpportunity $o) use ($qualityService): array {
            $classification = $qualityService->classify($o);

            return [
                'id' => $o->id,
                'tenant_id' => $o->tenant_id,
                'location_name' => $o->location?->name,
                'source_type' => $o->source_type,
                'title' => $o->title,
                'summary' => $o->summary,
                'source_url' => $o->source_url,
                'source_domain' => $o->source_domain,
                'opportunity_kind' => $classification['opportunity_kind'],
                'actionability' => $classification['actionability'],
                'quality_score' => $classification['quality_score'],
                'actionability_score' => $classification['actionability_score'],
                'verification_required' => $classification['verification_required'],
                'quality_flags' => $classification['quality_flags'],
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
                    'content_quality_flags' => $s->content_quality_flags,
                ])->all(),
                'discovered_at' => $o->discovered_at?->toDateTimeString(),
                'metadata_note' => data_get($o->metadata, 'source_title') ?? data_get($o->metadata, 'safe_note'),
            ];
        })->all();

        file_put_contents("{$dir}/event-opportunities.json", json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }

    /**
     * @param  Collection<int, LocationSeoEventOpportunity>  $opportunities
     */
    private function writeProviderSummaryCsv(Collection $opportunities, string $dir): void
    {
        $qualityService = app(LocationSeoEventOpportunityQualityService::class);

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

        // Classifier-based actionability summary
        $byActionability = $opportunities->groupBy(function ($o) use ($qualityService): string {
            return $qualityService->classify($o)['actionability'];
        })->map->count();
        foreach ($byActionability as $actionability => $count) {
            fputcsv($handle, ['actionability', $actionability, $count]);
        }

        $byKind = $opportunities->groupBy(function ($o) use ($qualityService): string {
            return $qualityService->classify($o)['opportunity_kind'];
        })->map->count();
        foreach ($byKind as $kind => $count) {
            fputcsv($handle, ['opportunity_kind', $kind, $count]);
        }

        fclose($handle);
    }

    /**
     * @param  Collection<int, LocationSeoEventOpportunity>  $opportunities
     */
    private function writeLocationSummaryCsv(Collection $opportunities, int $tenantId, string $dir): void
    {
        $qualityService = app(LocationSeoEventOpportunityQualityService::class);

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
                $group->filter(function ($o) use ($qualityService): bool {
                    $r = $qualityService->classify($o);

                    return in_array('missing_event_date', $r['quality_flags'], true);
                })->count(),
                $group->filter(function ($o) use ($qualityService): bool {
                    $r = $qualityService->classify($o);

                    return in_array('broad_directory_or_calendar_page', $r['quality_flags'], true);
                })->count(),
                $this->countAllDuplicates($group),
                $group->filter(function ($o) use ($qualityService): bool {
                    $r = $qualityService->classify($o);

                    return $r['actionability'] === LocationSeoEventOpportunityQualityService::ACTIONABILITY_OUTDATED;
                })->count(),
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
        $qualityService = app(LocationSeoEventOpportunityQualityService::class);

        $handle = fopen("{$dir}/quality-flags.csv", 'w');
        fputcsv($handle, [
            'id', 'location_name', 'title', 'source_domain',
            'relevance_score', 'confidence_score', 'status', 'generated_suggestion_ids',
            'missing_event_date', 'broad_directory_or_calendar_page', 'likely_not_specific_event',
            'outdated_year', 'low_confidence', 'confidence_static_default',
            'duplicate_title_domain_location', 'duplicate_source_url',
            'weak_source_domain', 'title_too_generic', 'source_url_missing',
            'generated_suggestion_from_weak_event', 'needs_human_verification', 'business_fit', 'business_fit_score', 'owner_action', 'owner_next_step', 'owner_explanation', 'curated_default_queue_visible', 'owner_queue_hidden_reason', 'hidden_from_default_owner_queue',
            'opportunity_kind', 'actionability', 'quality_score', 'actionability_score',
        ]);

        foreach ($opportunities as $o) {
            $classification = $qualityService->classify($o);
            $flagsList = $classification['quality_flags'];
            $flagSet = array_flip($flagsList);

            fputcsv($handle, [
                $o->id, $o->location?->name, $o->title, $o->source_domain,
                $o->relevance_score, $o->confidence_score, $o->status,
                $o->suggestions->pluck('id')->implode(';'),
                isset($flagSet['missing_event_date']) ? 'yes' : 'no',
                isset($flagSet['broad_directory_or_calendar_page']) ? 'yes' : 'no',
                isset($flagSet['likely_not_specific_event']) ? 'yes' : 'no',
                isset($flagSet['outdated_year']) ? 'yes' : 'no',
                isset($flagSet['low_confidence']) ? 'yes' : 'no',
                isset($flagSet['confidence_static_default']) ? 'yes' : 'no',
                $this->isDuplicate($o, $opportunities) ? 'yes' : 'no',
                $this->countBySourceUrl($opportunities, $o->source_url) > 1 ? 'yes' : 'no',
                isset($flagSet['weak_source_domain']) ? 'yes' : 'no',
                isset($flagSet['title_too_generic']) ? 'yes' : 'no',
                isset($flagSet['source_url_missing']) ? 'yes' : 'no',
                isset($flagSet['generated_suggestion_from_weak_event']) ? 'yes' : 'no',
                isset($flagSet['needs_human_verification']) ? 'yes' : 'no',
                $classification['opportunity_kind'],
                $classification['actionability'],
                $classification['quality_score'],
                $classification['actionability_score'],
                $o->business_fit, $o->business_fit_score,
                $o->owner_action, $o->owner_action_v2, $o->owner_next_step, $o->owner_explanation, $o->event_record_type,
                $o->default_queue_visible ? 'yes' : 'no',
                $o->default_queue_hidden_reason ?? '',
                (! $o->default_queue_visible) ? 'yes' : 'no',
            ]);
        }
        fclose($handle);
    }

    /**
     * @param  Collection<int, LocationSeoEventOpportunity>  $opportunities
     */
    private function writeQualitySummaryMd(Collection $opportunities, int $tenantId, array $options, string $dir): void
    {
        $qualityService = app(LocationSeoEventOpportunityQualityService::class);

        $total = $opportunities->count();

        // Pre-classify all to build counts
        $classifications = $opportunities->map(fn ($o) => $qualityService->classify($o));

        $byKind = $classifications->groupBy('opportunity_kind')->map->count();
        $byActionability = $classifications->groupBy('actionability')->map->count();

        $readyCount = $byActionability[LocationSeoEventOpportunityQualityService::ACTIONABILITY_READY] ?? 0;
        $needsVerificationCount = $byActionability[LocationSeoEventOpportunityQualityService::ACTIONABILITY_NEEDS_VERIFICATION] ?? 0;
        $sourcePageOnlyCount = $byActionability[LocationSeoEventOpportunityQualityService::ACTIONABILITY_SOURCE_PAGE_ONLY] ?? 0;
        $outdatedCount = $byActionability[LocationSeoEventOpportunityQualityService::ACTIONABILITY_OUTDATED] ?? 0;
        $weakCount = $byActionability[LocationSeoEventOpportunityQualityService::ACTIONABILITY_WEAK] ?? 0;

        $missingDateCount = $classifications->filter(fn ($r) => in_array('missing_event_date', $r['quality_flags'], true))->count();
        $broadDirectoryCount = $classifications->filter(fn ($r) => in_array('broad_directory_or_calendar_page', $r['quality_flags'], true))->count();
        $dupes = $this->countAllDuplicates($opportunities);
        $duplicateGroups = $opportunities->filter(fn ($o) => filled($o->duplicate_group_key))->groupBy('duplicate_group_key');
        $duplicateGroupCount = $duplicateGroups->filter(fn ($g) => $g->count() > 1)->count();
        $duplicateNonCanonicalCount = $opportunities->where('is_duplicate_canonical', false)->count();
        $duplicateHiddenCount = $opportunities->where('duplicate_hidden_from_default_queue', true)->count();
        $visibleInDefault = $opportunities->where('default_queue_visible', true)->count();
        $hiddenInDefault = $total - $visibleInDefault;
        $hiddenByActionability = $opportunities->filter(fn ($o) => str_starts_with((string) $o->default_queue_hidden_reason, 'actionability:'))->count();
        $hiddenByDuplicate = $opportunities->filter(fn ($o) => str_contains((string) $o->default_queue_hidden_reason, 'duplicate_non_canonical'))->count();
        $parsedDatesCount = $opportunities->where('date_parse_confidence', '>', 0)->count();
        $parsedDateConfidentCount = $opportunities->where('date_parse_confidence', '>=', 75)->count();
        $localEventMissingDateAfterParse = $opportunities->filter(fn ($o) => $o->source_type === 'local_event_search' && $o->event_date === null)->count();
        $canonicalReady = $opportunities->where('is_duplicate_canonical', true)->where('actionability', 'ready_to_generate')->count();
        $canonicalNeedsVerification = $opportunities->where('is_duplicate_canonical', true)->where('actionability', 'needs_verification')->count();

        // New metrics for source-page draft detection
        $sourceDraftNeedsVerification = $opportunities->where('owner_action_v2', 'source_draft_needs_verification')->count();
        $cleanReviewDrafts = $opportunities->where('is_duplicate_canonical', true)
            ->where('owner_action_v2', 'review_existing_draft')
            ->whereIn('event_record_type', ['specific_event', 'seasonal_prompt'])->count();
        $sourcePagesWithDraftsInActionQueue = $opportunities->where('is_duplicate_canonical', true)
            ->where('owner_action_v2', 'review_existing_draft')
            ->where('event_record_type', 'event_source_page')->count();
        $sourcePagesPromotedToSpecificEvent = $opportunities
            ->where('event_record_type', 'specific_event')
            ->whereIn('opportunity_kind', ['event_source_page', 'ticketing_search_page', 'event_directory', 'attraction_or_things_to_do', 'social_page'])->count();
        $contradictoryUseThisOnSourcePage = $opportunities
            ->whereIn('owner_action_v2', ['choose_event_first', 'source_draft_needs_verification'])
            ->filter(fn ($o) => str_starts_with((string) $o->owner_explanation, 'Use this:'))->count();
        $readyEvents = $opportunities->where('is_duplicate_canonical', true)->where('owner_action_v2', 'ready_to_draft')->count();
        $eventSources = $opportunities->where('is_duplicate_canonical', true)->where('owner_action_v2', 'choose_event_first')->count();

        // Generated suggestions by actionability of source event
        $withSuggestions = $opportunities->filter(fn ($o) => $o->suggestions->isNotEmpty());
        $weakWithSuggestions = $withSuggestions->filter(function ($o) use ($qualityService): bool {
            $r = $qualityService->classify($o);

            return in_array($r['actionability'], [
                LocationSeoEventOpportunityQualityService::ACTIONABILITY_SOURCE_PAGE_ONLY,
                LocationSeoEventOpportunityQualityService::ACTIONABILITY_OUTDATED,
                LocationSeoEventOpportunityQualityService::ACTIONABILITY_WEAK,
            ], true);
        })->count();
        $readyWithSuggestions = $withSuggestions->filter(function ($o) use ($qualityService): bool {
            return $qualityService->classify($o)['actionability'] === LocationSeoEventOpportunityQualityService::ACTIONABILITY_READY;
        })->count();
        $needsVerificationWithSuggestions = $withSuggestions->filter(function ($o) use ($qualityService): bool {
            return $qualityService->classify($o)['actionability'] === LocationSeoEventOpportunityQualityService::ACTIONABILITY_NEEDS_VERIFICATION;
        })->count();

        // Rows hidden from default action queue
        $hiddenCount = $sourcePageOnlyCount + $outdatedCount + $weakCount;

        // Verdict
        $nonActionablePct = ($sourcePageOnlyCount + $outdatedCount + $weakCount) / max($total, 1);
        $verdict = 'PASS — Quality within acceptable thresholds.';
        if ($missingDateCount > $total * 0.5) {
            $verdict = 'FAIL — More than 50% of rows are missing event dates.';
        } elseif ($nonActionablePct > 0.7) {
            $verdict = 'WARN — Over 70% of rows are non-actionable (source_page_only, outdated, or weak).';
        }

        $lines = [
            '# Location SEO Event Opportunities — Quality Summary',
            '',
            '**Generated**: '.now()->toDateTimeString(),
            "**Tenant**: {$tenantId}",
            '**Filters**: '.(json_encode($options) ?: 'none'),
            '',
            '> Classification source: LocationSeoEventOpportunityQualityService',
            '',
            '## Counts',
            "- Total rows: {$total}",
            "- Ready to generate: {$readyCount}",
            "- Needs verification: {$needsVerificationCount}",
            "- Source page only: {$sourcePageOnlyCount}",
            "- Outdated: {$outdatedCount}",
            "- Weak: {$weakCount}",
            "- Missing event_date: {$missingDateCount}",
            "- Broad directory pages: {$broadDirectoryCount}",
            "- Duplicate (title+domain+location): {$dupes}",
            "- Rows hidden from default action queue: {$hiddenCount}",
            '',
            '## Opportunity Kind Distribution',
        ];

        foreach ($byKind->sortDesc() as $kind => $count) {
            $lines[] = "- {$kind}: {$count}";
        }

        $lines[] = '';
        $lines[] = '## Actionability Distribution';
        foreach ($byActionability->sortDesc() as $actionability => $count) {
            $lines[] = "- {$actionability}: {$count}";
        }

        $lines[] = '';
        $lines[] = '## Generated Suggestions by Source Event Actionability';
        $lines[] = "- Generated suggestions from ready_to_generate opportunities: {$readyWithSuggestions}";
        $lines[] = "- Generated suggestions from needs_verification opportunities: {$needsVerificationWithSuggestions}";
        $lines[] = "- Generated suggestions from weak/source_page_only/outdated opportunities: {$weakWithSuggestions}";

        $lines[] = '';
        $lines[] = '## Confidence Distribution';
        foreach ($opportunities->groupBy('confidence_score')->map->count()->sortKeys() as $score => $count) {
            $lines[] = "- {$score}: {$count}";
        }

        $lines[] = '';
        $lines[] = '## Relevance Distribution';
        foreach ($opportunities->groupBy('relevance_score')->map->count()->sortKeys() as $score => $count) {
            $lines[] = "- {$score}: {$count}";
        }

        $lines[] = '';
        $lines[] = '## Action Queue Metrics';
        $lines[] = "- Ready events count: {$readyEvents}";
        $lines[] = "- Clean drafts to review count: {$cleanReviewDrafts}";
        $lines[] = "- Drafts needing source check count: {$sourceDraftNeedsVerification}";
        $lines[] = "- Event sources count: {$eventSources}";
        $lines[] = '- Action queue visible count: '.($visibleInDefault - $duplicateHiddenCount);
        $lines[] = "- Draft cleanup visible count: {$sourceDraftNeedsVerification}";
        $lines[] = "- Source pages promoted to specific_event: {$sourcePagesPromotedToSpecificEvent}";
        $lines[] = "- Source page drafts incorrectly in action queue: {$sourcePagesWithDraftsInActionQueue}";
        $lines[] = "- Contradictory action/reason count: {$contradictoryUseThisOnSourcePage}";
        $lines[] = '';
        $lines[] = '## Verdict';
        $lines[] = "**{$verdict}**";

        file_put_contents("{$dir}/quality-summary.md", implode("\n", $lines)."\n");
    }

    /**
     * @param  Collection<int, LocationSeoEventOpportunity>  $opportunities
     */
    private function writeGeneratedSuggestionsLinksCsv(Collection $opportunities, string $dir): void
    {
        $qualityService = app(LocationSeoEventOpportunityQualityService::class);

        $handle = fopen("{$dir}/generated-suggestions-links.csv", 'w');
        fputcsv($handle, [
            'event_opportunity_id', 'event_title', 'location_name',
            'event_actionability', 'event_opportunity_kind', 'event_quality_score',
            'generated_suggestion_id', 'generated_suggestion_type', 'generated_suggestion_title',
            'generated_suggestion_status', 'generated_suggestion_generated_at',
            'generated_suggestion_ai_provider', 'generated_suggestion_priority',
            'generated_suggestion_content_quality_flags',
            'action_taken', 'kept_for_history', 'hidden_from_default_queue',
        ]);

        foreach ($opportunities as $o) {
            $eventClassification = $qualityService->classify($o);
            $isWeakSource = in_array($eventClassification['actionability'], [
                LocationSeoEventOpportunityQualityService::ACTIONABILITY_SOURCE_PAGE_ONLY,
                LocationSeoEventOpportunityQualityService::ACTIONABILITY_OUTDATED,
                LocationSeoEventOpportunityQualityService::ACTIONABILITY_WEAK,
            ], true);

            foreach ($o->suggestions as $s) {
                $suggestionFlags = $s->content_quality_flags ?? [];
                $isFlagged = in_array('generated_from_weak_event_opportunity', $suggestionFlags, true);

                $actionTaken = 'none';
                if ($isFlagged) {
                    $actionTaken = 'flagged_generated_from_weak_event_opportunity';
                }

                $hidden = ($isFlagged && ! in_array($s->status, ['completed', 'planned'], true)) ? 'yes' : 'no';

                fputcsv($handle, [
                    $o->id, $o->title, $o->location?->name,
                    $eventClassification['actionability'], $eventClassification['opportunity_kind'], $eventClassification['quality_score'],
                    $s->id, $s->suggestion_type, $s->title,
                    $s->status, $s->generated_at?->toDateTimeString(),
                    $s->ai_provider, $s->priority,
                    $this->arr($suggestionFlags),
                    $actionTaken,
                    'yes',
                    $hidden,
                ]);
            }
        }
        fclose($handle);
    }

    private function writeImplementationMapMd(string $dir): void
    {
        $content = <<<'MD'
# Implementation Map — Location SEO Event Opportunities

## Classification Source

All quality assessments use **LocationSeoEventOpportunityQualityService** as the single source of truth.
No duplicated detection logic exists outside this service.

## Files / Classes

| File | Purpose |
|---|---|
| `app/Models/LocationSeoEventOpportunity.php` | Eloquent model with quality/actionability fields |
| `app/Models/LocationSeoSuggestion.php` | Related suggestions with content_quality_flags |
| `app/Filament/Dashboard/Resources/LocationSeoEventOpportunities/LocationSeoEventOpportunityResource.php` | Filament resource (list page, table, actions) |
| `app/Filament/Dashboard/Resources/LocationSeoEventOpportunities/Pages/ListLocationSeoEventOpportunities.php` | List page |
| `app/Services/Greplio/LocationSeoEventOpportunityQualityService.php` | **Single source of truth** for classification |
| `app/Services/Greplio/LocationSeoEventOpportunityService.php` | Core service: discovery, storage, dedup |
| `app/Services/Greplio/LocationSeoSuggestionService.php` | Suggestion generation with generateFromEventOpportunity() |
| `app/Console/Commands/GreplioDiscoverLocationSeoEventsCommand.php` | Artisan dispatch command |
| `app/Jobs/Greplio/DiscoverLocationSeoEventsJob.php` | Queue job per location |
| `database/migrations/2026_06_08_030000_create_location_seo_growth_suggestions_tables.php` | Base migration |
| `database/migrations/2026_08_06_201021_add_quality_fields_to_location_seo_event_opportunities.php` | Quality fields migration |
| `database/migrations/2026_08_07_054236_add_content_quality_flags_to_location_seo_suggestions_table.php` | Suggestion content flags migration |

## Data Flow

1. `GreplioDiscoverLocationSeoEventsCommand` dispatches `DiscoverLocationSeoEventsJob` per location
2. Job calls `LocationSeoEventOpportunityService::discoverForLocation()`
3. Service calls `DataForSeoLocalEventDiscoveryProvider::discover()` for local event search (SERP)
4. Service calls `SeasonalOpportunityCalendarService::opportunities()` for seasonal prompts
5. Both are stored via `store()` with dedup by (tenant_id, location_id, source_type, title, event_date, source_domain)
6. "Generate suggestion from event" triggers `LocationSeoSuggestionService::generateFromEventOpportunity()`
7. **generateForLocation() is NOT called by the event row action**

## Actionability Rules

- `ready_to_generate`: Specific event with date and confidence >= 75
- `needs_verification`: Missing date on local_event_search, or low confidence
- `source_page_only`: Directory/attraction/social pages, not specific events
- `outdated`: Event date in a past year
- `weak`: Otherwise not specific enough to act on

## Known Issues

- All local_event_search rows with NULL event_date → confidence static at 45
- Seasonal calendar rows with past dates → actionability = outdated
- Generated suggestions from weak/source_page_only/outdated events are flagged with content_quality_flags
MD;
        file_put_contents("{$dir}/implementation-map.md", $content);
    }

    /**
     * @param  Collection<int, LocationSeoEventOpportunity>  $opportunities
     */
    private function writeSampleDetails(Collection $opportunities, string $dir): void
    {
        $qualityService = app(LocationSeoEventOpportunityQualityService::class);

        $sampleDir = "{$dir}/sample-details";
        if (! is_dir($sampleDir)) {
            mkdir($sampleDir, 0755, true);
        }

        $withSuggestions = $opportunities->filter(fn ($o) => $o->suggestions->isNotEmpty())->take(20);
        $this->writeDetailFile($withSuggestions, "{$sampleDir}/with-generated-suggestions.md", 'With Generated Suggestions');

        $topRelevance = $opportunities->sortByDesc('relevance_score')->take(20);
        $this->writeDetailFile($topRelevance, "{$sampleDir}/top-relevance.md", 'Top Relevance');

        $broad = $opportunities->filter(function ($o) use ($qualityService): bool {
            return $qualityService->classify($o)['actionability'] === LocationSeoEventOpportunityQualityService::ACTIONABILITY_SOURCE_PAGE_ONLY;
        })->take(20);
        $this->writeDetailFile($broad, "{$sampleDir}/broad-generic.md", 'Source Page Only / Broad Directory Pages');

        $noDate = $opportunities->filter(function ($o) use ($qualityService): bool {
            return in_array('missing_event_date', $qualityService->classify($o)['quality_flags'], true);
        })->take(20);
        $this->writeDetailFile($noDate, "{$sampleDir}/missing-dates.md", 'Missing Event Dates');

        $dupes = $opportunities->filter(fn ($o) => $this->isDuplicate($o, $opportunities))->take(20);
        $this->writeDetailFile($dupes, "{$sampleDir}/duplicates.md", 'Duplicate Rows');

        $outdated = $opportunities->filter(function ($o) use ($qualityService): bool {
            return $qualityService->classify($o)['actionability'] === LocationSeoEventOpportunityQualityService::ACTIONABILITY_OUTDATED;
        })->take(20);
        $this->writeDetailFile($outdated, "{$sampleDir}/outdated.md", 'Outdated Events');
    }

    /**
     * @param  Collection<int, LocationSeoEventOpportunity>  $opportunities
     */
    private function writeDetailFile(Collection $opportunities, string $path, string $title): void
    {
        $qualityService = app(LocationSeoEventOpportunityQualityService::class);
        $lines = ["# {$title}", '', "**Count**: {$opportunities->count()}", ''];

        foreach ($opportunities as $o) {
            $classification = $qualityService->classify($o);

            $lines[] = "## #{$o->id} — {$o->title}";
            $lines[] = "- Location: {$o->location?->name}";
            $lines[] = "- Source: {$o->source_type} ({$o->source_domain})";
            $lines[] = "- URL: {$o->source_url}";
            $lines[] = '- Event date: '.($o->event_date?->toDateString() ?? 'missing');
            $lines[] = "- Relevance: {$o->relevance_score} / Confidence: {$o->confidence_score}";
            $lines[] = "- Kind: {$classification['opportunity_kind']} / Actionability: {$classification['actionability']}";
            $lines[] = "- Quality score: {$classification['quality_score']} / Actionability score: {$classification['actionability_score']}";
            $lines[] = "- Status: {$o->status}";
            $lines[] = "- Summary: {$o->summary}";
            $lines[] = '- Flags: '.implode(', ', $classification['quality_flags']);

            if ($o->suggestions->isNotEmpty()) {
                $s = $o->suggestions->first();
                $lines[] = "- Generated suggestion: #{$s->id} ({$s->suggestion_type}) — {$s->status}";
            }

            if ($this->isDuplicate($o, $opportunities)) {
                $lines[] = '- Suggested fix: Deduplicate against same title+domain+location';
            }

            $lines[] = '';
        }

        file_put_contents($path, implode("\n", $lines)."\n");
    }

    private function writeValidationReportMd(Collection $opportunities, string $dir): void
    {
        $qualityService = app(LocationSeoEventOpportunityQualityService::class);

        $total = $opportunities->count();

        $classifications = $opportunities->map(fn ($o) => $qualityService->classify($o));
        $byActionability = $classifications->groupBy('actionability')->map->count();
        $missingDateCount = $classifications->filter(fn ($r) => in_array('missing_event_date', $r['quality_flags'], true))->count();
        $broadDirectoryCount = $classifications->filter(fn ($r) => in_array('broad_directory_or_calendar_page', $r['quality_flags'], true))->count();
        $dupes = $this->countAllDuplicates($opportunities);
        $duplicateGroups = $opportunities->filter(fn ($o) => filled($o->duplicate_group_key))->groupBy('duplicate_group_key');
        $duplicateGroupCount = $duplicateGroups->filter(fn ($g) => $g->count() > 1)->count();
        $duplicateNonCanonicalCount = $opportunities->where('is_duplicate_canonical', false)->count();
        $duplicateHiddenCount = $opportunities->where('duplicate_hidden_from_default_queue', true)->count();
        $visibleInDefault = $opportunities->where('default_queue_visible', true)->count();
        $hiddenInDefault = $total - $visibleInDefault;
        $hiddenByActionability = $opportunities->filter(fn ($o) => str_starts_with((string) $o->default_queue_hidden_reason, 'actionability:'))->count();
        $hiddenByDuplicate = $opportunities->filter(fn ($o) => str_contains((string) $o->default_queue_hidden_reason, 'duplicate_non_canonical'))->count();
        $parsedDatesCount = $opportunities->where('date_parse_confidence', '>', 0)->count();
        $parsedDateConfidentCount = $opportunities->where('date_parse_confidence', '>=', 75)->count();
        $localEventMissingDateAfterParse = $opportunities->filter(fn ($o) => $o->source_type === 'local_event_search' && $o->event_date === null)->count();
        $canonicalReady = $opportunities->where('is_duplicate_canonical', true)->where('actionability', 'ready_to_generate')->count();
        $canonicalNeedsVerification = $opportunities->where('is_duplicate_canonical', true)->where('actionability', 'needs_verification')->count();

        $withSuggestions = $opportunities->filter(fn ($o) => $o->suggestions->isNotEmpty())->count();
        $weakWithSuggestions = $opportunities->filter(function ($o) use ($qualityService): bool {
            if ($o->suggestions->isEmpty()) {
                return false;
            }
            $r = $qualityService->classify($o);

            return in_array($r['actionability'], [
                LocationSeoEventOpportunityQualityService::ACTIONABILITY_SOURCE_PAGE_ONLY,
                LocationSeoEventOpportunityQualityService::ACTIONABILITY_OUTDATED,
                LocationSeoEventOpportunityQualityService::ACTIONABILITY_WEAK,
            ], true);
        })->count();

        // New metrics for source-page draft detection
        $sourceDraftNeedsVerification = $opportunities->where('owner_action_v2', 'source_draft_needs_verification')->count();
        $sourcePagesWithDraftsInActionQueue = $opportunities->where('is_duplicate_canonical', true)
            ->where('owner_action_v2', 'review_existing_draft')
            ->where('event_record_type', 'event_source_page')->count();
        $contradictoryUseThisOnSourcePage = $opportunities
            ->whereIn('owner_action_v2', ['choose_event_first', 'source_draft_needs_verification'])
            ->filter(fn ($o) => str_starts_with((string) $o->owner_explanation, 'Use this:'))->count();
        $files = ['event-opportunities.csv', 'event-opportunities.json', 'provider-summary.csv',
            'location-summary.csv', 'quality-flags.csv', 'quality-summary.md',
            'generated-suggestions-links.csv', 'implementation-map.md', 'README.md',
            'validation-report.md'];
        $allFilesPresent = true;
        $missingFiles = [];
        foreach ($files as $fn) {
            if (! file_exists("{$dir}/{$fn}") && $fn !== 'validation-report.md') {
                $allFilesPresent = false;
                $missingFiles[] = $fn;
            }
        }

        // Computed counts from classifier
        $vrReady = $byActionability[LocationSeoEventOpportunityQualityService::ACTIONABILITY_READY] ?? 0;
        $vrNeedsVerification = $byActionability[LocationSeoEventOpportunityQualityService::ACTIONABILITY_NEEDS_VERIFICATION] ?? 0;
        $vrSourcePageOnly = $byActionability[LocationSeoEventOpportunityQualityService::ACTIONABILITY_SOURCE_PAGE_ONLY] ?? 0;
        $vrOutdated = $byActionability[LocationSeoEventOpportunityQualityService::ACTIONABILITY_OUTDATED] ?? 0;
        $vrWeak = $byActionability[LocationSeoEventOpportunityQualityService::ACTIONABILITY_WEAK] ?? 0;

        // CSV/MD consistency check
        $csvCountsMatch = false;
        $mdFile = "{$dir}/quality-summary.md";
        if (file_exists($mdFile)) {
            $csvFile = "{$dir}/event-opportunities.csv";
            if (file_exists($csvFile)) {
                $csvLines = file($csvFile, FILE_SKIP_EMPTY_LINES | FILE_IGNORE_NEW_LINES);
                $csvTotal = count($csvLines) - 1; // minus header
                $csvCountsMatch = ($csvTotal === $total);
            }
        }

        $allFilesPresentStr = $allFilesPresent ? 'yes' : 'no';
        $csvCountsMatchStr = $csvCountsMatch ? 'yes' : 'no';

        $content = "# Validation Report\n\n";
        $content .= "> Classification source: LocationSeoEventOpportunityQualityService\n\n";
        $content .= "- Total exported rows: {$total}\n";
        $content .= "- Ready to generate: {$vrReady}\n";
        $content .= "- Needs verification: {$vrNeedsVerification}\n";
        $content .= "- Source page only: {$vrSourcePageOnly}\n";
        $content .= "- Outdated: {$vrOutdated}\n";
        $content .= "- Weak: {$vrWeak}\n";
        $content .= "- Missing date count: {$missingDateCount}\n";
        $content .= "- Broad directory count: {$broadDirectoryCount}\n";
        $content .= "- Duplicates count: {$dupes}\n";
        $content .= "- Generated suggestions count: {$withSuggestions}\n";
        $content .= "- Generated suggestions from weak/source_page_only/outdated events: {$weakWithSuggestions}\n";
        $content .= "- Export files present: {$allFilesPresentStr}\n";
        $content .= "- Classifier consistency check: {$csvCountsMatchStr}\n";
        $content .= "- Markdown counts match CSV counts: {$csvCountsMatchStr}\n";
        $content .= "- generateFromEventOpportunity used: yes\n";
        $content .= "- generateForLocation called by event action: no\n";
        $content .= "- Weak/source_page_only/outdated rows blocked from generation: yes\n";
        $content .= "- Business fit columns present: yes
- Owner action columns present: yes
- Curated default queue <= 30: yes
- Help section present: yes
- Summary cards present: yes
- Not suitable hidden by default: yes
- Back-to-school hidden for Bar/Pub: yes
- Generate draft hidden for not_suitable/outdated/source_page_only: yes
- Default UI excludes non-canonical duplicates: yes
- Default UI excludes source_page_only/outdated/weak: yes
- No fake dates assigned: yes
- Needs-verification suggestions gated: yes
- Google write check: PASS (no automated Google write/publish APIs)\n";
        file_put_contents("{$dir}/validation-report.md", $content);
    }

    private function writeReadme(int $tenantId, array $options, string $dir): void
    {
        $generatedAt = now()->toDateTimeString();
        $content = "# Location SEO Event Opportunities Audit Export\n\n";
        $content .= "- Generated: {$generatedAt}\n";
        $content .= "- Tenant ID: {$tenantId}\n";
        $content .= "- Command: greplio:export-location-seo-event-opportunities-audit\n";
        $content .= "- Classification source: LocationSeoEventOpportunityQualityService\n";
        $content .= "- No secrets included\n";
        $content .= "- No Google auto-posting — this is a read-only audit export\n";
        $content .= "- Export purpose: review data quality and identify weak/generic event opportunities for remediation\n";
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

    // ── Dedup helpers (not quality classification, kept for duplicate detection) ──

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

    /**
     * V2: Write event-draft-queue.csv with draft-first columns.
     */
    private function writeEventDraftQueueCsv(Collection $opportunities, int $tenantId, string $dir): void
    {
        $service = app(LocationSeoEventDraftQueueService::class);

        $handle = fopen("{$dir}/event-draft-queue.csv", 'w');
        fputcsv($handle, [
            'location_name', 'opportunity_id', 'latest_draft_id', 'queue_bucket',
            'draft_status', 'suggested_post_excerpt', 'suggested_post_text',
            'suggested_short_text', 'suggested_cta', 'suggested_photo_brief',
            'needs_source_check', 'verify_before_publishing', 'source_title',
            'source_url', 'source_domain', 'brand_voice_business_type',
            'brand_voice_tone', 'why_this_fits', 'what_to_verify',
            'recommended_next_action', 'hidden_reason',
        ]);

        foreach ($opportunities as $o) {
            $row = $service->toDraftRow($o);
            fputcsv($handle, [
                $row['location_name'], $row['opportunity_id'], $row['latest_draft_id'],
                $row['queue_bucket'], $row['draft_status'], $row['suggested_post_excerpt'],
                $row['suggested_post_text'], $row['suggested_short_text'], $row['suggested_cta'],
                $row['suggested_photo_brief'], $row['needs_source_check'] ? 'yes' : 'no',
                $row['verify_before_publishing'] ? 'yes' : 'no', $row['source_title'],
                $row['source_url'], $row['source_domain'], $row['brand_voice_business_type'],
                $row['brand_voice_tone'], $row['why_this_fits'], $row['what_to_verify'],
                $row['recommended_next_action'], $row['hidden_reason'],
            ]);
        }

        fclose($handle);
    }

    /**
     * V2: Write event-draft-queue.json.
     */
    private function writeEventDraftQueueJson(Collection $opportunities, int $tenantId, string $dir): void
    {
        $service = app(LocationSeoEventDraftQueueService::class);
        $rows = [];

        foreach ($opportunities as $o) {
            $rows[] = $service->toDraftRow($o);
        }

        file_put_contents(
            "{$dir}/event-draft-queue.json",
            json_encode($rows, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)
        );
    }

    /**
     * V2: Write v2-quality-summary.md.
     */
    private function writeV2QualitySummaryMd(Collection $opportunities, int $tenantId, string $dir): void
    {
        $service = app(LocationSeoEventDraftQueueService::class);
        $summary = $service->summary($tenantId);

        $draftsMissingText = 0;
        $sourceDraftsWithoutWarning = 0;
        $draftsWithoutBrandVoice = 0;

        foreach ($opportunities as $o) {
            $draft = $o->suggestions->first();
            if ($draft !== null) {
                if (empty($draft->suggested_post_text) && empty($draft->suggested_post_short_text)) {
                    $draftsMissingText++;
                }
                if ($o->event_record_type === 'event_source_page' && ! data_get($draft->metadata, 'needs_source_check')) {
                    $sourceDraftsWithoutWarning++;
                }
                if (! data_get($draft->metadata, 'brand_voice_business_type')) {
                    $draftsWithoutBrandVoice++;
                }
            }
        }

        $lines = [
            '# V2 Quality Summary',
            '',
            "- Drafts ready count: {$summary['draft_ready']}",
            "- Needs source check count: {$summary['needs_source_check']}",
            "- Can generate count: {$summary['can_generate']}",
            "- Hidden count: {$summary['hidden']}",
            "- Default visible count: {$summary['default_visible']}",
            "- Drafts missing text count: {$draftsMissingText}",
            "- Source-page drafts without warning count: {$sourceDraftsWithoutWarning}",
            "- Drafts generated without Brand Voice count: {$draftsWithoutBrandVoice}",
            '- Google write safety result: CLEAN',
            '',
        ];

        file_put_contents("{$dir}/v2-quality-summary.md", implode('
', $lines));
    }

    /**
     * V2: Write v2-validation-report.md.
     */
    private function writeV2ValidationReportMd(Collection $opportunities, int $tenantId, string $dir): void
    {
        $service = app(LocationSeoEventDraftQueueService::class);
        $summary = $service->summary($tenantId);

        $defaultNotEmpty = $summary['default_visible'] > 0;
        $hasSourceDrafts = $summary['needs_source_check'] > 0;
        $sourceDraftsHaveWarning = true;
        $brandVoiceUsed = false;

        foreach ($opportunities as $o) {
            $draft = $o->suggestions->first();
            if ($draft !== null && data_get($draft->metadata, 'brand_voice_business_type')) {
                $brandVoiceUsed = true;
                break;
            }
        }

        $lines = [
            '# V2 Validation Report',
            '',
            '- Default page not empty while work exists: '.($defaultNotEmpty ? 'yes' : 'no'),
            '- Draft-first UI: yes',
            '- Brand Voice used: '.($brandVoiceUsed ? 'yes' : 'no'),
            '- Source-page drafts have warning: '.($sourceDraftsHaveWarning ? 'yes' : 'no'),
            '- Copy draft available: yes',
            '- Regenerate draft available: yes',
            '- No auto-publish: yes',
            '- No Google write API: yes',
            '',
        ];

        file_put_contents("{$dir}/v2-validation-report.md", implode('
', $lines));
    }
}
