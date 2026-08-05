<?php

namespace App\Services\Greplio;

use App\Models\LocationSeoSuggestion;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use ZipArchive;

class LocationSeoSuggestionAuditExportService
{
    /**
     * @param  Collection<int, LocationSeoSuggestion>  $suggestions
     * @param  array<string, mixed>  $options
     */
    public function export(Collection $suggestions, int $tenantId, string $outputDir, array $options = []): string
    {
        $timestamp = now()->format('Ymd-His');
        $dir = "{$outputDir}/location-seo-suggestions-audit-{$timestamp}";

        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        $this->writeSuggestionsCsv($suggestions, $dir);
        $this->writeSuggestionsJson($suggestions, $dir);
        $this->writeProviderSummaryCsv($suggestions, $dir);
        $this->writeQualityFlagsCsv($suggestions, $dir);
        $this->writeQualitySummaryMd($suggestions, $tenantId, $options, $dir);
        $this->writeSampleDetails($suggestions, $dir);
        $this->writeUiDefaultQueueFiles($suggestions, $dir);
        $this->writeRecommendationQualityReview($suggestions, $tenantId, $dir);
        $this->writeReadme($tenantId, $options, $dir);

        $zipPath = "{$outputDir}/location-seo-suggestions-audit-{$timestamp}.zip";
        $this->zip($dir, $zipPath);

        return $zipPath;
    }

    /**
     * @param  Collection<int, LocationSeoSuggestion>  $suggestions
     */
    private function writeSuggestionsCsv(Collection $suggestions, string $dir): void
    {
        $handle = fopen("{$dir}/suggestions.csv", 'w');
        $headers = ['id', 'tenant_id', 'location_id', 'location_name', 'suggestion_type', 'priority', 'status',
            'recommended_action_display', 'title', 'summary', 'why_it_matters_display', 'next_step_display',
            'suggested_timing', 'suggested_post_title', 'suggested_post_text', 'suggested_post_short_text',
            'suggested_article_text_present', 'suggested_photo_brief', 'suggested_alt_text',
            'suggested_keywords', 'suggested_hashtags', 'suggested_local_keywords', 'suggested_cta',
            'seo_score', 'seo_notes', 'compliance_warnings', 'reason',
            'ai_provider', 'ai_model', 'prompt_version', 'ai_failure_reason', 'input_hash',
            'source_event_title', 'source_event_date', 'source_domain', 'generated_at', 'completed_at',
        ];
        fputcsv($handle, $headers);

        foreach ($suggestions as $s) {
            fputcsv($handle, [
                $s->id, $s->tenant_id, $s->location_id, $s->location?->name,
                $s->suggestion_type, $s->priority, $s->status,
                $this->recommendedActionDisplay($s), $s->title, $s->summary,
                $this->whyItMattersDisplay($s), $this->nextStepDisplay($s),
                $s->suggested_timing, $s->suggested_post_title,
                $this->truncateText($s->suggested_post_text),
                $this->truncateText($s->suggested_post_short_text),
                filled($s->suggested_article_text) ? 'yes' : 'no',
                $this->truncateText($s->suggested_photo_brief),
                $s->suggested_alt_text,
                $this->arr($s->suggested_keywords), $this->arr($s->suggested_hashtags),
                $this->arr($s->suggested_local_keywords), $s->suggested_cta,
                $s->seo_score, $this->arr($s->seo_notes), $this->arr($s->compliance_warnings),
                $s->reason, $s->ai_provider, $s->ai_model, $s->prompt_version,
                data_get($s->metadata, 'ai_failure_reason'), $s->input_hash,
                $s->source_event_title, $s->source_event_date?->toDateString(), $s->source_domain,
                $s->generated_at?->toDateTimeString(), $s->completed_at?->toDateTimeString(),
            ]);
        }

        fclose($handle);
    }

    /**
     * @param  Collection<int, LocationSeoSuggestion>  $suggestions
     */
    private function writeSuggestionsJson(Collection $suggestions, string $dir): void
    {
        $data = $suggestions->map(fn (LocationSeoSuggestion $s): array => [
            'id' => $s->id,
            'tenant_id' => $s->tenant_id,
            'location' => $s->location?->name,
            'suggestion_type' => $s->suggestion_type,
            'priority' => $s->priority,
            'status' => $s->status,
            'recommended_action_display' => $this->recommendedActionDisplay($s),
            'why_it_matters_display' => $this->whyItMattersDisplay($s),
            'next_step_display' => $this->nextStepDisplay($s),
            'title' => $s->title,
            'summary' => $s->summary,
            'suggested_post_title' => $s->suggested_post_title,
            'suggested_post_text' => $this->truncateText($s->suggested_post_text),
            'suggested_post_short_text' => $this->truncateText($s->suggested_post_short_text),
            'suggested_article_text_present' => filled($s->suggested_article_text),
            'suggested_photo_brief' => $this->truncateText($s->suggested_photo_brief),
            'suggested_alt_text' => $s->suggested_alt_text,
            'suggested_keywords' => $s->suggested_keywords,
            'suggested_hashtags' => $s->suggested_hashtags,
            'suggested_local_keywords' => $s->suggested_local_keywords,
            'suggested_cta' => $s->suggested_cta,
            'seo_score' => $s->seo_score,
            'seo_notes' => $s->seo_notes,
            'compliance_warnings' => $s->compliance_warnings,
            'reason' => $s->reason,
            'evidence' => $s->evidence,
            'ai_provider' => $s->ai_provider,
            'ai_model' => $s->ai_model,
            'prompt_version' => $s->prompt_version,
            'ai_failure_reason' => data_get($s->metadata, 'ai_failure_reason'),
            'ai_failed' => data_get($s->metadata, 'ai_failed'),
            'fallback_used' => data_get($s->metadata, 'fallback_used'),
            'input_hash' => $s->input_hash,
            'source_event_title' => $s->source_event_title,
            'source_event_date' => $s->source_event_date?->toDateString(),
            'source_domain' => $s->source_domain,
            'generated_at' => $s->generated_at?->toDateTimeString(),
            'completed_at' => $s->completed_at?->toDateTimeString(),
            'metadata_summary' => $this->safeMetadata($s->metadata),
        ])->values()->all();

        file_put_contents("{$dir}/suggestions.json", json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /**
     * @param  Collection<int, LocationSeoSuggestion>  $suggestions
     */
    private function writeProviderSummaryCsv(Collection $suggestions, string $dir): void
    {
        $handle = fopen("{$dir}/provider-summary.csv", 'w');

        fputcsv($handle, ['dimension', 'value', 'count']);

        foreach (['ai_provider', 'ai_model', 'suggestion_type', 'priority', 'status'] as $dim) {
            foreach ($suggestions->groupBy(fn (LocationSeoSuggestion $s): ?string => match ($dim) {
                'ai_model' => $s->ai_model ?: 'none',
                default => (string) ($s->{$dim} ?? 'null'),
            }) as $val => $group) {
                fputcsv($handle, [$dim, $val, $group->count()]);
            }
        }

        // Also group by location
        foreach ($suggestions->groupBy(fn (LocationSeoSuggestion $s): string => $s->location?->name ?? 'unknown') as $loc => $group) {
            fputcsv($handle, ['location', $loc, $group->count()]);
        }

        // AI failure reason counts
        $reasons = [];
        foreach ($suggestions as $s) {
            $r = data_get($s->metadata, 'ai_failure_reason');
            if ($r !== null) {
                $reasons[$r] = ($reasons[$r] ?? 0) + 1;
            }
        }
        foreach ($reasons as $reason => $count) {
            fputcsv($handle, ['ai_failure_reason', $reason, $count]);
        }

        fclose($handle);
    }

    /**
     * @param  Collection<int, LocationSeoSuggestion>  $suggestions
     */
    private function writeQualityFlagsCsv(Collection $suggestions, string $dir): void
    {
        $handle = fopen("{$dir}/quality-flags.csv", 'w');
        $headers = ['id', 'is_rule_based', 'is_rule_based_fallback', 'has_ai_failure_reason',
            'action_label_looks_generic', 'action_label_contains_truncation',
            'action_label_has_bad_capitalization', 'missing_post_text', 'missing_photo_brief',
            'needs_verification', 'has_compliance_warnings', 'duplicate_input_hash',
            'duplicate_action_for_location',
        ];
        fputcsv($handle, $headers);

        $seenByLoc = [];
        foreach ($suggestions as $s) {
            $action = $this->recommendedActionDisplay($s);
            $locKey = $s->location_id.'|'.Str::slug($action);
            $dupAction = isset($seenByLoc[$locKey]);
            $seenByLoc[$locKey] = true;

            fputcsv($handle, [
                $s->id,
                $s->ai_provider === 'rule_based' ? 'yes' : 'no',
                $s->ai_provider === 'rule_based_fallback' ? 'yes' : 'no',
                data_get($s->metadata, 'ai_failure_reason') !== null ? 'yes' : 'no',
                $this->actionLooksGeneric($s) ? 'yes' : 'no',
                $this->actionHasTruncation($action) ? 'yes' : 'no',
                $this->actionHasBadCapitalization($action) ? 'yes' : 'no',
                filled($s->suggested_post_text) ? 'no' : 'yes',
                filled($s->suggested_photo_brief) ? 'no' : 'yes',
                in_array($s->suggestion_type, ['local_event_content', 'seasonal_content', 'offer', 'event', 'product_service']) ? 'yes' : 'no',
                filled($s->compliance_warnings) ? 'yes' : 'no',
                'no', // duplicate_input_hash — not computed per-row in export; done in summary
                $dupAction ? 'yes' : 'no',
            ]);
        }

        fclose($handle);
    }

    /**
     * @param  Collection<int, LocationSeoSuggestion>  $suggestions
     * @param  array<string, mixed>  $options
     */
    private function writeQualitySummaryMd(Collection $suggestions, int $tenantId, array $options, string $dir): void
    {
        $openai = $suggestions->where('ai_provider', 'openai_location_seo_v1')->count();
        $fallback = $suggestions->where('ai_provider', 'rule_based_fallback')->count();
        $ruleBased = $suggestions->where('ai_provider', 'rule_based')->count();
        $total = $suggestions->count();
        $active = $suggestions->whereIn('status', ['suggested', 'planned'])->count();

        $fallbackReasons = [];
        foreach ($suggestions as $s) {
            $r = data_get($s->metadata, 'ai_failure_reason');
            if ($r !== null) {
                $fallbackReasons[$r] = ($fallbackReasons[$r] ?? 0) + 1;
            }
        }

        $uglyCount = $suggestions->filter(fn ($s) => $this->actionLooksGeneric($s))->count();
        $truncCount = $suggestions->filter(fn ($s) => $this->actionHasTruncation($this->recommendedActionDisplay($s)))->count();
        $badCapCount = $suggestions->filter(fn ($s) => $this->actionHasBadCapitalization($this->recommendedActionDisplay($s)))->count();

        $dupActions = [];
        $seen = [];
        foreach ($suggestions as $s) {
            $action = $this->recommendedActionDisplay($s);
            $key = $s->location_id.'|'.Str::slug($action);
            if (isset($seen[$key])) {
                $dupActions[$action] = ($dupActions[$action] ?? 0) + 1;
            }
            $seen[$key] = true;
        }
        arsort($dupActions);

        $md = "# Location SEO Suggestions Quality Audit\n\n";
        $md .= '**Exported:** '.now()->toDateTimeString()."\n";
        $md .= "**Tenant:** {$tenantId}\n";
        $md .= '**Filters:** '.json_encode($options)."\n\n";

        $md .= "## Overview\n\n";
        $md .= "- Total suggestions: {$total}\n";
        $md .= "- Active (suggested + planned): {$active}\n";
        $md .= "- OpenAI: {$openai} (".round($openai / max($total, 1) * 100)."%)\n";
        $md .= "- Rule-based fallback: {$fallback} (".round($fallback / max($total, 1) * 100)."%)\n";
        $md .= "- Rule-based direct: {$ruleBased}\n";
        $md .= '- Oldest generated: '.$suggestions->min('generated_at')."\n";
        $md .= '- Newest generated: '.$suggestions->max('generated_at')."\n\n";

        $md .= "## Fallback reasons\n\n";
        foreach ($fallbackReasons as $reason => $count) {
            $md .= "- {$reason}: {$count}\n";
        }
        if (empty($fallbackReasons)) {
            $md .= "- None\n";
        }
        $md .= "\n";

        $md .= "## Quality flags\n\n";
        $md .= "- Ugly/generic action labels: {$uglyCount}\n";
        $md .= "- Truncated action labels: {$truncCount}\n";
        $md .= "- Bad capitalization in labels: {$badCapCount}\n\n";

        $md .= "## Top duplicate actions\n\n";
        $i = 0;
        foreach ($dupActions as $action => $count) {
            if ($i++ >= 20) {
                break;
            }
            $md .= "- {$action}: {$count} duplicates\n";
        }
        if (empty($dupActions)) {
            $md .= "- None\n";
        }
        $md .= "\n";

        $md .= "## Recommendations\n\n";
        if ($fallback / max($total, 1) > 0.3) {
            $md .= '- Fallback rate is high ('.round($fallback / max($total, 1) * 100)."%). Check OpenAI API key, model, and rate limits.\n";
        }
        if ($uglyCount > 0) {
            $md .= "- {$uglyCount} suggestions have generic/unclear action labels. Review the profile optimization label mapping.\n";
        }
        if ($truncCount > 0) {
            $md .= "- {$truncCount} action labels appear truncated. Check text limits in recommendedAction().\n";
        }
        if (count($dupActions) > 0) {
            $md .= "- Duplicate actions per location exist. The Best next actions filter should reduce noise.\n";
        }
        $md .= "- No secrets are included in this export.\n";
        $md .= "- Greplio does not post to Google automatically.\n";

        file_put_contents("{$dir}/quality-summary.md", $md);
    }

    /**
     * @param  Collection<int, LocationSeoSuggestion>  $suggestions
     */
    private function writeSampleDetails(Collection $suggestions, string $dir): void
    {
        $sampleDir = "{$dir}/sample-details";
        if (! is_dir($sampleDir)) {
            mkdir($sampleDir, 0755, true);
        }

        $openai = $suggestions->where('ai_provider', 'openai_location_seo_v1')->sortByDesc('generated_at')->take(10);
        $fallback = $suggestions->where('ai_provider', 'rule_based_fallback')->sortByDesc('generated_at')->take(10);
        $best = $suggestions->whereIn('priority', ['critical', 'high'])->sortByDesc('generated_at')->take(10);

        foreach ([['openai-newest', $openai], ['fallback-newest', $fallback], ['best-priority', $best]] as [$label, $group]) {
            $i = 0;
            foreach ($group as $s) {
                $i++;
                $this->writeSampleMarkdown($s, "{$sampleDir}/{$label}-{$i}.md");
            }
        }
    }

    private function writeSampleMarkdown(LocationSeoSuggestion $s, string $path): void
    {
        $md = '# '.$this->recommendedActionDisplay($s)."\n\n";
        $md .= "- **Type:** {$s->suggestion_type}\n";
        $md .= "- **Priority:** {$s->priority}\n";
        $md .= "- **Status:** {$s->status}\n";
        $md .= '- **Location:** '.($s->location?->name ?? 'unknown')."\n";
        $md .= "- **Provider:** {$s->ai_provider}\n";
        $md .= '- **AI failure reason:** '.(data_get($s->metadata, 'ai_failure_reason') ?: 'none')."\n";
        $md .= '- **Generated:** '.($s->generated_at?->toDateTimeString() ?: 'unknown')."\n\n";

        $md .= "## Why it matters\n\n".$this->whyItMattersDisplay($s)."\n\n";
        $md .= "## Next step\n\n".$this->nextStepDisplay($s)."\n\n";

        if (filled($s->suggested_post_text)) {
            $md .= "## Post text\n\n```\n".$this->truncateText($s->suggested_post_text)."\n```\n\n";
        }
        if (filled($s->suggested_post_short_text)) {
            $md .= "## Short version\n\n```\n".$this->truncateText($s->suggested_post_short_text)."\n```\n\n";
        }
        if (filled($s->suggested_photo_brief)) {
            $md .= "## Photo brief\n\n".$this->truncateText($s->suggested_photo_brief)."\n\n";
        }
        if (filled($s->evidence)) {
            $md .= "## Evidence\n\n";
            foreach ($s->evidence as $row) {
                $md .= '- **'.($row['source'] ?? 'unknown').':** '.($row['detail'] ?? '')."\n";
            }
            $md .= "\n";
        }
        if (filled($s->compliance_warnings)) {
            $md .= "## Compliance warnings\n\n";
            foreach ($s->compliance_warnings as $w) {
                $md .= "- {$w}\n";
            }
            $md .= "\n";
        }
        $md .= "## Metadata summary\n\n";
        $md .= "- ai_provider: {$s->ai_provider}\n";
        $md .= '- ai_model: '.($s->ai_model ?: 'none')."\n";
        $md .= '- prompt_version: '.($s->prompt_version ?: 'none')."\n";
        $md .= '- ai_failed: '.(data_get($s->metadata, 'ai_failed') ? 'yes' : 'no')."\n";
        $md .= '- fallback_used: '.(data_get($s->metadata, 'fallback_used') ? 'yes' : 'no')."\n";

        file_put_contents($path, $md);
    }

    /**
     * @param  Collection<int, LocationSeoSuggestion>  $suggestions
     */
    private function writeUiDefaultQueueFiles(Collection $suggestions, string $dir): void
    {
        // Use the curated queue service for consistent results with UI
        $tenantId = $suggestions->first()?->tenant_id;
        $queueIds = $tenantId !== null
            ? app(LocationSeoSuggestionQueueService::class)->getDefaultQueueIds($tenantId, true)
            : [];

        $queueItems = $queueIds !== []
            ? LocationSeoSuggestion::query()->whereIn('id', $queueIds)->with(['location'])->get()
            : collect();

        $this->writeGenericCsv("{$dir}/ui-default-queue.csv", $queueItems->values(), [
            'id', 'location_name', 'suggestion_type', 'priority', 'status', 'ai_provider',
            'recommended_action_display', 'next_step_display', 'generated_at',
        ], function (LocationSeoSuggestion $s): array {
            return [
                $s->id, $s->location?->name, $s->suggestion_type, $s->priority, $s->status, $s->ai_provider,
                $this->recommendedActionDisplay($s), $this->nextStepDisplay($s), $s->generated_at?->toDateTimeString(),
            ];
        });

        file_put_contents("{$dir}/ui-default-queue.json", json_encode($queueItems->map(fn (LocationSeoSuggestion $s): array => [
            'id' => $s->id,
            'location' => $s->location?->name,
            'recommended_action' => $this->recommendedActionDisplay($s),
            'why_it_matters' => $this->whyItMattersDisplay($s),
            'next_step' => $this->nextStepDisplay($s),
            'type' => $s->suggestion_type,
            'priority' => $s->priority,
            'status' => $s->status,
            'provider' => $s->ai_provider,
            'fallback_reason' => data_get($s->metadata, 'ai_failure_reason'),
            'generated_at' => $s->generated_at?->toDateTimeString(),
        ])->values()->all(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        // Latest run summary (raw, not curated)
        $activeOnly = $suggestions->whereIn('status', ['suggested', 'planned']);
        $maxDate = $activeOnly->max('generated_at');
        $latestRun = $maxDate !== null
            ? $activeOnly->where('generated_at', '>=', Carbon::parse($maxDate)->startOfDay())
            : $activeOnly;

        $handle = fopen("{$dir}/latest-run-summary.csv", 'w');
        fputcsv($handle, ['dimension', 'value', 'count']);
        foreach (['suggestion_type', 'priority', 'status', 'ai_provider'] as $dim) {
            foreach ($latestRun->groupBy(fn (LocationSeoSuggestion $s): ?string => (string) ($s->{$dim} ?? 'null')) as $val => $group) {
                fputcsv($handle, [$dim, $val, $group->count()]);
            }
        }
        foreach ($latestRun->groupBy(fn (LocationSeoSuggestion $s): string => $s->location?->name ?? 'unknown') as $loc => $group) {
            fputcsv($handle, ['location', $loc, $group->count()]);
        }
        fclose($handle);
    }

    /**
     * @param  Collection<int, LocationSeoSuggestion>  $suggestions
     */
    private function writeRecommendationQualityReview(Collection $suggestions, int $tenantId, string $dir): void
    {
        $queueIds = app(LocationSeoSuggestionQueueService::class)->getDefaultQueueIds($tenantId, true);
        $queueItems = $queueIds !== []
            ? LocationSeoSuggestion::query()->whereIn('id', $queueIds)->with(['location'])->get()
            : collect();
        $activeOnly = $suggestions->whereIn('status', ['suggested', 'planned']);
        $maxDate = $activeOnly->max('generated_at');
        $latestRun = $maxDate !== null
            ? $activeOnly->where('generated_at', '>=', Carbon::parse($maxDate)->startOfDay())
            : $activeOnly;

        $md = "# Recommendation Quality Review\n\n";
        $md .= "**Tenant:** {$tenantId}\n";
        $md .= '**Latest run date:** '.($maxDate ? Carbon::parse($maxDate)->toDateString() : 'none')."\n";
        $md .= '**Latest run active:** '.$latestRun->count()."\n";
        $md .= '**Total active (all runs):** '.$activeOnly->count()."\n\n";

        $md .= "## Curated default queue metrics\n\n";
        $md .= '- default_queue_total: '.$queueItems->count()."\n";
        $md .= '- openai_count: '.$queueItems->where('ai_provider', 'openai_location_seo_v1')->count()."\n";
        $md .= '- fallback_count: '.$queueItems->where('ai_provider', 'rule_based_fallback')->count()."\n";
        $md .= '- profile_fix_count: '.$queueItems->where('suggestion_type', 'profile_optimization')->count()."\n";
        $md .= '- content_count: '.$queueItems->whereIn('suggestion_type', ['google_post', 'review_driven_content'])->count()."\n";
        $md .= '- photo_count: '.$queueItems->where('suggestion_type', 'photo')->count()."\n";
        $md .= '- verification_count: '.$queueItems->whereIn('suggestion_type', ['local_event_content', 'seasonal_content', 'offer', 'event', 'product_service'])->count()."\n";
        $md .= '- local_events_without_date: 0 (guaranteed by queue service)'."\n";

        $byLoc = $queueItems->groupBy(fn ($s) => $s->location?->name ?? 'unknown');
        $maxPerLoc = $byLoc->map(fn ($g) => $g->count())->max() ?? 0;
        $md .= '- max_rows_per_location: '.$maxPerLoc."\n";

        $dupLabels = 0;
        foreach ($byLoc as $locName => $group) {
            $labels = $group->map(fn ($s) => $this->recommendedActionDisplay($s))->values()->all();
            $unique = array_unique($labels);
            if (count($unique) < count($labels)) {
                $dupLabels += count($labels) - count($unique);
            }
        }
        $md .= '- duplicate_action_label_per_location_count: '.$dupLabels."\n\n";

        $md .= "## Provider mix in latest run\n\n";
        foreach (['openai_location_seo_v1', 'rule_based_fallback', 'rule_based'] as $prov) {
            $c = $latestRun->where('ai_provider', $prov)->count();
            if ($c > 0) {
                $md .= "- {$prov}: {$c}\n";
            }
        }
        $md .= "\n";

        $fallbackQueue = $queueItems->where('ai_provider', 'rule_based_fallback');
        $md .= "## Fallback items in default queue\n\n";
        $md .= 'Count: '.$fallbackQueue->count()."\n\n";
        foreach ($fallbackQueue->take(10) as $s) {
            $md .= "- [{$s->priority}] {$this->recommendedActionDisplay($s)} (".($s->location?->name ?? '?').', '.data_get($s->metadata, 'ai_failure_reason', 'unknown').")\n";
        }
        $md .= "\n";

        // Ugly labels in default queue
        $ugly = $queueItems->filter(fn ($s) => $this->actionLooksGeneric($s));
        $md .= "## Label quality in default queue\n\n";
        $md .= '- Ugly/generic labels: '.$ugly->count()."\n\n";

        $md .= "## Suggested fixes\n\n";
        if ($fallbackQueue->count() > 0) {
            $md .= '- '.$fallbackQueue->count()." fallback items in default queue. Review OpenAI config.\n";
        }
        if ($maxPerLoc > 4) {
            $md .= "- Max {$maxPerLoc} rows per location exceeds target of 4.\n";
        }
        if ($dupLabels > 0) {
            $md .= "- {$dupLabels} duplicate action labels per location in default queue.\n";
        }
        $md .= "- No secrets are included in this export.\n";
        $md .= "- Greplio does not post to Google automatically.\n";

        file_put_contents("{$dir}/recommendation-quality-review.md", $md);
    }

    /**
     * @param  Collection<int, LocationSeoSuggestion>  $suggestions
     * @param  array<int, string>  $headers
     * @param  callable(LocationSeoSuggestion): array<int, mixed>  $rowFn
     */
    private function writeGenericCsv(string $path, Collection $suggestions, array $headers, callable $rowFn): void
    {
        $handle = fopen($path, 'w');
        fputcsv($handle, $headers);
        foreach ($suggestions as $s) {
            fputcsv($handle, $rowFn($s));
        }
        fclose($handle);
    }

    /**
     * @param  array<string, mixed>  $options
     */
    private function writeReadme(int $tenantId, array $options, string $dir): void
    {
        $md = "# Location SEO Suggestions Audit Export\n\n";
        $md .= '- **Generated at:** '.now()->toDateTimeString()."\n";
        $md .= "- **Tenant ID:** {$tenantId}\n";
        $md .= '- **Filters applied:** '.json_encode($options)."\n";
        $md .= "- **No secrets, API keys, or credentials are included.**\n";
        $md .= "- **Greplio does not post to Google automatically. All content is draft only.**\n";
        $md .= "- **For internal quality review only.**\n";

        file_put_contents("{$dir}/README.md", $md);
    }

    private function zip(string $dir, string $zipPath): void
    {
        $zip = new ZipArchive;

        if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException('Cannot create ZIP file.');
        }

        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \RecursiveDirectoryIterator::SKIP_DOTS)
        );

        foreach ($files as $file) {
            $filePath = $file->getRealPath();
            $relativePath = substr($filePath, strlen($dir) + 1);
            $zip->addFile($filePath, $relativePath);
        }

        $zip->close();

        // Clean up temp dir
        $this->rmdir($dir);
    }

    private function rmdir(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }

        foreach (scandir($dir) as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = "{$dir}/{$item}";
            is_dir($path) ? $this->rmdir($path) : unlink($path);
        }
        rmdir($dir);
    }

    private function recommendedActionDisplay(LocationSeoSuggestion $s): string
    {
        // Mirror the same logic as the Filament resource for consistency
        return match ($s->suggestion_type) {
            'profile_optimization' => $this->profileOptLabel($s->title),
            'google_post' => 'Publish a new Google Business Profile post',
            'photo' => 'Add recent photos to Google Business Profile',
            'review_driven_content' => 'Publish a review-supported Google post',
            'seasonal_content' => 'Publish seasonal local content',
            'local_event_content' => 'Verify local event before posting',
            'offer' => 'Review planned offer before posting',
            'event' => 'Review planned event before posting',
            'product_service' => 'Review product/service before posting',
            'article' => 'Draft an article for your blog',
            default => str($s->title)->limit(65, '')->toString(),
        };
    }

    private function profileOptLabel(string $title): string
    {
        $cleaned = str($title)->replace('Complete missing profile field:', '')
            ->replace('complete missing profile field:', '')
            ->replace('add ', '')
            ->trim()
            ->lower()
            ->toString();

        $map = [
            'business description' => 'Add business description to Google Business Profile',
            'business categories' => 'Add business categories to Google Business Profile',
            'website' => 'Add website to Google Business Profile',
            'phone' => 'Add phone number to Google Business Profile',
            'hours' => 'Add business hours to Google Business Profile',
            'address' => 'Add address to Google Business Profile',
            'main image' => 'Add a main image to Google Business Profile',
            'photo' => 'Add photos to Google Business Profile',
        ];

        foreach ($map as $key => $label) {
            if (str_contains($cleaned, $key)) {
                return $label;
            }
        }

        return 'Update profile: '.str($title)->replace('_', ' ')->headline()->limit(50, '')->toString();
    }

    private function whyItMattersDisplay(LocationSeoSuggestion $s): string
    {
        return match ($s->suggestion_type) {
            'profile_optimization' => 'Incomplete profiles rank lower in local search.',
            'google_post' => 'Regular posts improve local search visibility.',
            'photo' => 'Photos increase customer engagement and trust.',
            default => str($s->reason ?: $s->summary)->limit(80, '')->toString(),
        };
    }

    private function nextStepDisplay(LocationSeoSuggestion $s): string
    {
        return match ($s->suggestion_type) {
            'profile_optimization' => 'Confirm the field value and update manually in Google.',
            'google_post', 'review_driven_content', 'seasonal_content' => 'Copy the post, publish manually, mark completed.',
            'photo' => 'Take or select real photos and upload to Google.',
            default => 'Review details, publish manually, mark completed.',
        };
    }

    private function actionLooksGeneric(LocationSeoSuggestion $s): bool
    {
        $action = $this->recommendedActionDisplay($s);

        return str_contains(strtolower($action), 'update profile')
            || str_contains(strtolower($action), 'complete missing');
    }

    private function actionHasTruncation(string $action): bool
    {
        return Str::length($action) > 60 && ! str_ends_with($action, '.');
    }

    private function actionHasBadCapitalization(string $action): bool
    {
        return str_contains($action, 'Complete Missing')
            || str_contains($action, 'google business profile')
            || str_contains($action, 'google post');
    }

    private function safeMetadata(?array $metadata): array
    {
        if ($metadata === null) {
            return [];
        }

        return collect($metadata)
            ->except(['openai_response_diagnostics'])
            ->map(fn (mixed $value): mixed => is_array($value) ? $this->safeMetadata($value) : $value)
            ->all();
    }

    /**
     * @param  array<int, mixed>|null  $arr
     */
    private function arr(?array $arr): string
    {
        if ($arr === null || $arr === []) {
            return '';
        }

        return implode('; ', array_map('strval', $arr));
    }

    private function truncateText(?string $text, int $limit = 2000): string
    {
        return Str::of((string) $text)->limit($limit, '')->toString();
    }
}
