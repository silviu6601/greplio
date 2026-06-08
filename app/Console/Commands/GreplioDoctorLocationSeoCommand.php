<?php

namespace App\Console\Commands;

use App\Models\LocationBusinessPost;
use App\Models\LocationGrowthPlan;
use App\Models\LocationSeoEventOpportunity;
use App\Models\LocationSeoProviderTask;
use App\Models\LocationSeoSnapshot;
use App\Models\LocationSeoSuggestion;
use App\Services\Greplio\LocationSeoSuggestions\OpenAiLocationSeoException;
use App\Services\Greplio\LocationSeoSuggestions\OpenAiLocationSeoGenerator;
use App\Services\Greplio\LocationSeoSuggestionService;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Schema;

class GreplioDoctorLocationSeoCommand extends Command
{
    protected $signature = 'greplio:doctor-location-seo
        {--tenant-id= : Tenant id}
        {--location-id= : Location id}
        {--live-ai : Send a tiny safe OpenAI structured-output check}';

    protected $description = 'Show safe Location SEO Growth Suggestions configuration.';

    public function handle(LocationSeoSuggestionService $suggestionService, OpenAiLocationSeoGenerator $openAiGenerator): int
    {
        $diagnostics = $suggestionService->diagnostics();
        $rows = [
            ['location_seo_enabled', $this->yesNo((bool) config('services.greplio.location_seo_enabled', true))],
            ['daily_enabled', $this->yesNo((bool) config('services.greplio.location_seo_daily_enabled', true))],
            ['ai_enabled', $this->yesNo((bool) $diagnostics['ai_enabled'])],
            ['provider', (string) config('services.greplio.location_seo_provider', 'openai')],
            ['has_openai_key', $this->yesNo((bool) $diagnostics['has_openai_key'])],
            ['has_model', $this->yesNo((bool) $diagnostics['has_model'])],
            ['model', filled($diagnostics['model']) ? (string) $diagnostics['model'] : 'not configured'],
            ['base_url', (string) $diagnostics['openai_base_url']],
            ['openai_timeout', (string) $diagnostics['openai_timeout']],
            ['openai_connect_timeout', (string) $diagnostics['openai_connect_timeout']],
            ['openai_retries', (string) $diagnostics['openai_retries']],
            ['openai_max_output_tokens', (string) $diagnostics['openai_max_output_tokens']],
            ['openai_reasoning_effort', (string) $diagnostics['openai_reasoning_effort']],
            ['expert_mode_enabled', $this->yesNo((bool) config('services.greplio.location_seo_expert_mode_enabled', true))],
            ['dataforseo_configured', $this->yesNo(filled(config('services.dataforseo.login')) && filled(config('services.dataforseo.password')))],
            ['event_intelligence_enabled', $this->yesNo((bool) config('services.greplio.location_seo_event_intelligence_enabled', true))],
            ['event_search_provider', (string) config('services.greplio.location_seo_event_search_provider', 'dataforseo')],
            ['lookahead_days', (string) config('services.greplio.location_seo_event_lookahead_days', 45)],
            ['seasonal_calendar_enabled', $this->yesNo((bool) config('services.greplio.location_seo_seasonal_calendar_enabled', true))],
            ['last_event_discovery_at', (string) (LocationSeoEventOpportunity::query()->latest('discovered_at')->value('discovered_at') ?: 'never')],
        ];

        foreach ([
            'location_seo_snapshots',
            'location_business_posts',
            'location_seo_event_opportunities',
            'location_growth_plans',
            'location_seo_suggestions',
        ] as $table) {
            $rows[] = ['table_'.$table, $this->yesNo(Schema::hasTable($table))];
        }

        if (filled($this->option('tenant-id')) || filled($this->option('location-id'))) {
            $tenantId = filled($this->option('tenant-id')) ? (int) $this->option('tenant-id') : null;
            $locationId = filled($this->option('location-id')) ? (int) $this->option('location-id') : null;

            $rows = array_merge($rows, [
                ['snapshots', (string) $this->scopedCount(LocationSeoSnapshot::query(), $tenantId, $locationId)],
                ['business_posts', (string) $this->scopedCount(LocationBusinessPost::query(), $tenantId, $locationId)],
                ['event_opportunities', (string) $this->scopedCount(LocationSeoEventOpportunity::query(), $tenantId, $locationId)],
                ['seasonal_opportunities', (string) $this->scopedCount(LocationSeoEventOpportunity::query()->where('source_type', 'seasonal_calendar'), $tenantId, $locationId)],
                ['local_event_opportunities', (string) $this->scopedCount(LocationSeoEventOpportunity::query()->where('source_type', 'local_event_search'), $tenantId, $locationId)],
                ['pending_dataforseo_tasks', (string) $this->scopedCount(LocationSeoProviderTask::query()->where('status', 'pending'), $tenantId, $locationId)],
                ['growth_plans', (string) $this->scopedCount(LocationGrowthPlan::query(), $tenantId, $locationId)],
                ['suggestions', (string) $this->scopedCount(LocationSeoSuggestion::query(), $tenantId, $locationId)],
                ['ai_suggestions', (string) $this->scopedCount(LocationSeoSuggestion::query()->where('ai_provider', 'like', 'openai%'), $tenantId, $locationId)],
                ['rule_based_suggestions', (string) $this->scopedCount(LocationSeoSuggestion::query()->whereIn('ai_provider', ['rule_based', 'rule_based_fallback']), $tenantId, $locationId)],
                ['latest_ai_failure_reason', (string) ($this->latestSuggestionValue('metadata->ai_failure_reason', $tenantId, $locationId) ?: 'none')],
                ['latest_provider_used', (string) ($this->latestSuggestionValue('ai_provider', $tenantId, $locationId) ?: 'none')],
                ['latest_suggestion_generated_at', (string) ($this->latestSuggestionValue('generated_at', $tenantId, $locationId) ?: 'never')],
            ]);
        }

        $this->table(['Check', 'Value'], $rows);

        if ($this->option('live-ai')) {
            $this->table(['Live AI Check', 'Value'], $this->liveAiRows($openAiGenerator));
        }

        return self::SUCCESS;
    }

    private function yesNo(bool $value): string
    {
        return $value ? 'yes' : 'no';
    }

    private function scopedCount(Builder $query, ?int $tenantId, ?int $locationId): int
    {
        return $query
            ->when($tenantId !== null, fn (Builder $query): Builder => $query->where('tenant_id', $tenantId))
            ->when($locationId !== null, fn (Builder $query): Builder => $query->where('location_id', $locationId))
            ->count();
    }

    private function latestSuggestionValue(string $column, ?int $tenantId, ?int $locationId): mixed
    {
        $suggestion = LocationSeoSuggestion::query()
            ->when($tenantId !== null, fn (Builder $query): Builder => $query->where('tenant_id', $tenantId))
            ->when($locationId !== null, fn (Builder $query): Builder => $query->where('location_id', $locationId))
            ->latest('generated_at')
            ->first();

        if (! $suggestion instanceof LocationSeoSuggestion) {
            return null;
        }

        return $column === 'metadata->ai_failure_reason'
            ? data_get($suggestion->metadata, 'ai_failure_reason')
            : data_get($suggestion, $column);
    }

    /**
     * @return array<int, array<int, string>>
     */
    private function liveAiRows(OpenAiLocationSeoGenerator $openAiGenerator): array
    {
        try {
            $suggestions = $openAiGenerator->liveCheck();

            return [
                ['live_ai_check', $suggestions === [] ? 'failed' : 'ok'],
                ['suggestions_returned', (string) count($suggestions)],
            ];
        } catch (OpenAiLocationSeoException $exception) {
            return array_merge([
                ['live_ai_check', 'failed'],
                ['failure_reason', $exception->safeReason],
            ], $this->diagnosticRows($exception->diagnostics));
        } catch (\Throwable) {
            return [
                ['live_ai_check', 'failed'],
                ['failure_reason', 'openai_unknown_error'],
            ];
        }
    }

    /**
     * @param  array<string, mixed>  $diagnostics
     * @return array<int, array<int, string>>
     */
    private function diagnosticRows(array $diagnostics): array
    {
        return collect($diagnostics)
            ->only(['response_status', 'content_types', 'output_item_count', 'content_item_count', 'text_length', 'incomplete_reason', 'max_output_tokens_sent', 'reasoning_effort'])
            ->map(fn (mixed $value, string $key): array => [$key, is_array($value) ? implode(',', $value) : (string) $value])
            ->values()
            ->all();
    }
}
