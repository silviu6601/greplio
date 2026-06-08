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
            'post_drafts_created' => 0,
            'photo_briefs_created' => 0,
            'article_drafts_created' => 0,
            'ai_used' => 0,
            'rule_based_used' => 0,
            'ai_fallbacks' => 0,
            'skipped' => 0,
            'errors' => 0,
        ];

        $this->locations()->chunkById(50, function ($locations) use (&$counts, $service): void {
            foreach ($locations as $location) {
                $counts['locations_checked']++;

                try {
                    $result = $service->generateForLocation($location, [
                        'provider' => $this->option('provider') ?: null,
                        'dry_run' => (bool) $this->option('dry-run'),
                    ]);
                    $counts['suggestions_created'] += $result['generated'];
                    $counts['post_drafts_created'] += $result['post_drafts_created'];
                    $counts['photo_briefs_created'] += $result['photo_briefs_created'];
                    $counts['article_drafts_created'] += $result['article_drafts_created'];
                    $counts['ai_used'] += $result['ai_used'];
                    $counts['rule_based_used'] += $result['rule_based_used'];
                    $counts['ai_fallbacks'] += $result['ai_fallbacks'];
                    $counts['skipped'] += $result['skipped'];
                } catch (\Throwable) {
                    $counts['errors']++;
                }
            }
        });

        $this->line(json_encode($counts, JSON_PRETTY_PRINT));
        $this->line(sprintf(
            'suggestions_created=%d post_drafts_created=%d photo_briefs_created=%d article_drafts_created=%d ai_used=%d rule_based_used=%d ai_fallbacks=%d',
            $counts['suggestions_created'],
            $counts['post_drafts_created'],
            $counts['photo_briefs_created'],
            $counts['article_drafts_created'],
            $counts['ai_used'],
            $counts['rule_based_used'],
            $counts['ai_fallbacks'],
        ));

        return $counts['errors'] > 0 ? self::FAILURE : self::SUCCESS;
    }

    private function locations(): Builder
    {
        return Location::query()
            ->when(! $this->option('all-tenants'), fn (Builder $query): Builder => $query->where('tenant_id', (int) $this->option('tenant-id')))
            ->when(filled($this->option('location-id')), fn (Builder $query): Builder => $query->whereKey((int) $this->option('location-id')))
            ->orderBy('id');
    }
}
