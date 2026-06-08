<?php

namespace App\Console\Commands;

use App\Models\Location;
use App\Services\Greplio\LocationSeoSuggestionService;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

class GreplioGenerateLocationSeoSuggestionsCommand extends Command
{
    protected $signature = 'greplio:generate-location-seo-suggestions
        {--tenant-id= : Tenant id}
        {--location-id= : Location id}
        {--all-tenants : Process all tenants}
        {--provider= : rule_based or openai}
        {--force : Reserved for forced refresh}
        {--dry-run : Count only without writes}';

    protected $description = 'Generate location SEO growth suggestions.';

    public function handle(LocationSeoSuggestionService $service): int
    {
        if (! ((bool) $this->option('all-tenants') || filled($this->option('tenant-id')))) {
            $this->error('Provide --tenant-id or --all-tenants.');

            return self::FAILURE;
        }

        $counts = [
            'locations_checked' => 0,
            'suggestions_created' => 0,
            'suggestions_updated' => 0,
            'suggestions_unchanged' => 0,
            'provider_upgraded' => 0,
            'post_drafts_created' => 0,
            'photo_briefs_created' => 0,
            'article_drafts_created' => 0,
            'ai_attempted' => 0,
            'ai_success' => 0,
            'ai_used' => 0,
            'rule_based_used' => 0,
            'ai_fallbacks' => 0,
            'fallback_reasons' => [],
            'seasonal_bootstrap_created' => 0,
            'seasonal_bootstrap_duplicates' => 0,
            'openai_response_diagnostics' => [],
            'skipped' => 0,
            'errors' => 0,
        ];

        if ($this->getOutput()->isVerbose()) {
            $diagnostics = $service->diagnostics($this->option('provider') ?: null);
            $this->line('requested_provider='.$diagnostics['requested_provider']);
            $this->line('resolved_provider='.$diagnostics['resolved_provider']);
            $this->line('ai_enabled='.$this->yesNo((bool) $diagnostics['ai_enabled']));
            $this->line('has_openai_key='.$this->yesNo((bool) $diagnostics['has_openai_key']));
            $this->line('has_model='.$this->yesNo((bool) $diagnostics['has_model']));
            $this->line('model='.(filled($diagnostics['model']) ? $diagnostics['model'] : 'not configured'));
            $this->line('openai_base_url='.$diagnostics['openai_base_url']);
        }

        $this->locations()->chunkById(50, function ($locations) use (&$counts, $service): void {
            foreach ($locations as $location) {
                $counts['locations_checked']++;

                try {
                    $result = $service->generateForLocation($location, [
                        'provider' => $this->option('provider') ?: null,
                        'dry_run' => (bool) $this->option('dry-run'),
                        'force' => (bool) $this->option('force'),
                    ]);
                    $counts['suggestions_created'] += (int) ($result['created'] ?? $result['generated']);
                    $counts['suggestions_updated'] += (int) ($result['updated'] ?? 0);
                    $counts['suggestions_unchanged'] += (int) ($result['unchanged'] ?? 0);
                    $counts['provider_upgraded'] += (int) ($result['provider_upgraded'] ?? 0);
                    $counts['post_drafts_created'] += $result['post_drafts_created'];
                    $counts['photo_briefs_created'] += $result['photo_briefs_created'];
                    $counts['article_drafts_created'] += $result['article_drafts_created'];
                    $counts['ai_attempted'] += (int) ($result['ai_attempted'] ?? 0);
                    $counts['ai_success'] += (int) ($result['ai_success'] ?? 0);
                    $counts['ai_used'] += $result['ai_used'];
                    $counts['rule_based_used'] += $result['rule_based_used'];
                    $counts['ai_fallbacks'] += $result['ai_fallbacks'];
                    foreach (($result['fallback_reasons'] ?? []) as $reason => $count) {
                        $counts['fallback_reasons'][$reason] = ($counts['fallback_reasons'][$reason] ?? 0) + $count;
                    }
                    $counts['seasonal_bootstrap_created'] += (int) data_get($result, 'event_bootstrap.seasonal_created', 0);
                    $counts['seasonal_bootstrap_duplicates'] += (int) data_get($result, 'event_bootstrap.seasonal_duplicates_skipped', 0);
                    if (! empty($result['openai_response_diagnostics'] ?? [])) {
                        $counts['openai_response_diagnostics'] = $result['openai_response_diagnostics'];
                    }
                    $counts['skipped'] += $result['skipped'];
                } catch (\Throwable) {
                    $counts['errors']++;
                }
            }
        });

        $summaryCounts = $counts;
        unset($summaryCounts['openai_response_diagnostics']);

        $this->line(json_encode($summaryCounts, JSON_PRETTY_PRINT));
        $this->line(sprintf(
            'suggestions_created=%d suggestions_updated=%d provider_upgraded=%d post_drafts_created=%d photo_briefs_created=%d article_drafts_created=%d ai_used=%d rule_based_used=%d ai_fallbacks=%d',
            $counts['suggestions_created'],
            $counts['suggestions_updated'],
            $counts['provider_upgraded'],
            $counts['post_drafts_created'],
            $counts['photo_briefs_created'],
            $counts['article_drafts_created'],
            $counts['ai_used'],
            $counts['rule_based_used'],
            $counts['ai_fallbacks'],
        ));

        if ($this->getOutput()->isVerbose()) {
            $this->line('ai_attempted='.$counts['ai_attempted']);
            $this->line('ai_success='.$counts['ai_success']);
            $this->line('suggestions_created/updated='.$counts['suggestions_created'].'/'.$counts['suggestions_updated']);
            $this->line('suggestions_unchanged='.$counts['suggestions_unchanged']);
            $this->line('provider_upgraded='.$counts['provider_upgraded']);
            $this->line('seasonal_bootstrap_created='.$counts['seasonal_bootstrap_created']);
            $this->line('fallback_reasons='.json_encode($counts['fallback_reasons'], JSON_UNESCAPED_SLASHES));

            foreach (['response_status', 'content_types', 'output_item_count', 'content_item_count', 'text_length', 'incomplete_reason', 'max_output_tokens_sent', 'reasoning_effort'] as $key) {
                if (array_key_exists($key, $counts['openai_response_diagnostics'])) {
                    $value = is_array($counts['openai_response_diagnostics'][$key])
                        ? implode(',', $counts['openai_response_diagnostics'][$key])
                        : (string) $counts['openai_response_diagnostics'][$key];
                    $this->line($key.'='.$value);
                }
            }
        }

        return $counts['errors'] > 0 ? self::FAILURE : self::SUCCESS;
    }

    private function locations(): Builder
    {
        return Location::query()
            ->when(! $this->option('all-tenants'), fn (Builder $query): Builder => $query->where('tenant_id', (int) $this->option('tenant-id')))
            ->when(filled($this->option('location-id')), fn (Builder $query): Builder => $query->whereKey((int) $this->option('location-id')))
            ->orderBy('id');
    }

    private function yesNo(bool $value): string
    {
        return $value ? 'yes' : 'no';
    }
}
