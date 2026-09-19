<?php

namespace App\Console\Commands;

use App\Models\ContentIdea;
use App\Models\Location;
use App\Models\Tenant;
use App\Services\Greplio\ContentIdeas\ContentOpportunityFactsBuilder;
use App\Services\Greplio\ContentIdeas\ContentOpportunityIntelligenceEngine;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use ZipArchive;

/**
 * Step 29A — build the Content Ideas step artifact.
 *
 * Read-only: it never calls a provider and never changes customer data. It
 * records the prompt contract, the per-location active ideas, the grounded
 * context summary, the deterministic metrics and a secret scan so a human can
 * review the strategy without opening the database.
 */
#[Signature('greplio:content-ideas:archive {--tenant-id=2 : Tenant to snapshot} {--label=greplio-content-ideas-step29a : Artifact directory name}')]
#[Description('Build the read-only Step 29A Content Ideas review artifact.')]
class GreplioContentIdeasArchiveCommand extends Command
{
    public function handle(
        ContentOpportunityIntelligenceEngine $engine,
        ContentOpportunityFactsBuilder $facts,
    ): int {
        $tenant = Tenant::query()->find((int) $this->option('tenant-id'));

        if ($tenant === null) {
            $this->error('--tenant-id must exist.');

            return self::FAILURE;
        }

        $label = (string) $this->option('label');
        $base = storage_path('app/greplio/content-ideas/'.$label);
        $production = $base.'/production';

        File::ensureDirectoryExists($production);

        $locations = Location::query()->where('tenant_id', $tenant->id)->orderBy('id')->get();
        $ideasByLocation = [];
        $metrics = [
            'generated_at' => now()->toIso8601String(),
            'tenant_id' => (int) $tenant->id,
            'locations' => 0,
            'active_ideas' => 0,
            'post_next' => 0,
            'good_ideas' => 0,
            'used' => 0,
            'dismissed' => 0,
            'retired' => 0,
            'prepared_posts' => 0,
            'max_active_per_location' => 0,
        ];

        foreach ($locations as $location) {
            $ideas = ContentIdea::query()
                ->where('location_id', $location->id)
                ->orderByRaw("case status when 'post_next' then 0 when 'good_idea' then 1 when 'used' then 2 when 'dismissed' then 3 else 4 end")
                ->get();

            $active = $ideas->whereIn('status', ContentIdea::ACTIVE_STATUSES);
            $context = $facts->build($location);

            $metrics['locations']++;
            $metrics['active_ideas'] += $active->count();
            $metrics['post_next'] += $ideas->where('status', ContentIdea::STATUS_POST_NEXT)->count();
            $metrics['good_ideas'] += $ideas->where('status', ContentIdea::STATUS_GOOD_IDEA)->count();
            $metrics['used'] += $ideas->where('status', ContentIdea::STATUS_USED)->count();
            $metrics['dismissed'] += $ideas->where('status', ContentIdea::STATUS_DISMISSED)->count();
            $metrics['retired'] += $ideas->where('status', ContentIdea::STATUS_RETIRED)->count();
            $metrics['prepared_posts'] += $ideas->whereNotNull('prepared_as_post_id')->count();
            $metrics['max_active_per_location'] = max($metrics['max_active_per_location'], $active->count());

            $ideasByLocation[] = [
                'location_id' => (int) $location->id,
                'location' => (string) $location->name,
                'city' => $location->city,
                'active' => $active->count(),
                'context_facts_used' => $context['fact_keys'],
                'context_warnings' => $context['warnings'],
                'ideas' => $ideas->map(fn (ContentIdea $idea): array => [
                    'status' => $idea->status,
                    'freshness' => $idea->freshness,
                    'title' => $idea->title,
                    'why_now' => $idea->why_now,
                    'content_angle' => $idea->content_angle,
                    'key_points' => $idea->key_points,
                    'suggested_visual' => $idea->suggested_visual,
                    'evidence_basis' => $idea->evidence_basis,
                    'prepared_as_post_id' => $idea->prepared_as_post_id !== null ? (int) $idea->prepared_as_post_id : null,
                    'provider' => $idea->provider,
                    'model' => $idea->model,
                ])->values()->all(),
            ];
        }

        File::put($production.'/ideas.json', $this->pretty($ideasByLocation));
        File::put($production.'/metrics.json', $this->pretty($metrics));
        File::put($base.'/prompt.json', $this->pretty($engine->promptForArtifact()));
        File::put($base.'/README.md', $this->readme($tenant, $metrics));
        File::put($base.'/source-manifest.json', $this->pretty([
            'generated_at' => now()->toIso8601String(),
            'git_head' => trim((string) @shell_exec('git rev-parse HEAD')),
            'files' => $this->sourceFiles(),
        ]));

        $secretScan = $this->secretScan([$production.'/ideas.json', $base.'/prompt.json', $base.'/README.md']);
        File::put($base.'/secret-scan.json', $this->pretty($secretScan));

        $sums = [];

        foreach (File::allFiles($base) as $file) {
            if ($file->getFilename() === 'SHA256SUMS') {
                continue;
            }

            $sums[] = hash_file('sha256', $file->getPathname()).'  '.str_replace($base.'/', '', $file->getPathname());
        }

        sort($sums);
        File::put($base.'/SHA256SUMS', implode("\n", $sums)."\n");

        $zipPath = $base.'.zip';
        $zip = new ZipArchive;

        if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true) {
            foreach (File::allFiles($base) as $file) {
                $zip->addFile($file->getPathname(), $label.'/'.str_replace($base.'/', '', $file->getPathname()));
            }

            $zip->close();
        }

        $this->line('artifact_dir: '.$base);
        $this->line('artifact_zip: '.$zipPath);
        $this->line('artifact_sha256: '.hash_file('sha256', $zipPath));
        $this->line('secret_scan: '.($secretScan['passed'] ? 'PASS' : 'FAIL'));
        $this->line('metrics: '.json_encode($metrics, JSON_UNESCAPED_SLASHES));

        return self::SUCCESS;
    }

    /**
     * @param  array<string, mixed>  $metrics
     */
    private function readme(Tenant $tenant, array $metrics): string
    {
        return implode("\n", [
            '# Step 29A — Content Ideas',
            '',
            'Canonical Content Opportunity Intelligence: one "Post next" idea plus up to two',
            'more good ideas per location, decided by the configured Content Strategist model',
            'and grounded only in verified, customer-approved business signals.',
            '',
            '- Tenant: '.$tenant->name.' (id '.$tenant->id.')',
            '- Prompt version: '.ContentOpportunityIntelligenceEngine::PROMPT_VERSION,
            '- Task: content_opportunity (provider/model from services.greplio.ai_manager)',
            '- Locations: '.$metrics['locations'],
            '- Active ideas: '.$metrics['active_ideas'].' (Post next '.$metrics['post_next'].', Good ideas '.$metrics['good_ideas'].')',
            '- History: Used '.$metrics['used'].' · Dismissed '.$metrics['dismissed'].' · Retired '.$metrics['retired'],
            '- Prepared posts linked: '.$metrics['prepared_posts'],
            '',
            'Files:',
            '- prompt.json — the exact system prompt and output schema sent to the model.',
            '- production/ideas.json — every stored idea per location with its plain-language basis.',
            '- production/metrics.json — the deterministic counts above.',
            '- source-manifest.json — git HEAD and the source files that implement the step.',
            '- secret-scan.json — no credentials, keys or tokens are stored in this artifact.',
            '',
        ]);
    }

    /**
     * @param  array<int, string>  $paths
     * @return array{passed: bool, matches: array<int, string>}
     */
    private function secretScan(array $paths): array
    {
        $pattern = '/(sk-[a-z0-9]{16,}|api[_-]?key\s*[:=]|authorization:\s*bearer|password\s*[:=])/i';
        $matches = [];

        foreach ($paths as $path) {
            if (! File::exists($path)) {
                continue;
            }

            if (preg_match_all($pattern, (string) File::get($path), $found) > 0) {
                $matches[] = basename($path).': '.implode(', ', array_slice($found[0], 0, 3));
            }
        }

        return ['passed' => $matches === [], 'matches' => $matches];
    }

    /**
     * @return array<int, string>
     */
    private function sourceFiles(): array
    {
        return [
            'app/Models/ContentIdea.php',
            'app/Services/Greplio/ContentIdeas/ContentOpportunityFactsBuilder.php',
            'app/Services/Greplio/ContentIdeas/ContentOpportunityIntelligenceEngine.php',
            'app/Services/Greplio/ContentIdeas/ContentOpportunityMaterializer.php',
            'app/Services/Greplio/ContentIdeas/ContentOpportunityResult.php',
            'app/Services/Greplio/ContentIdeas/ContentIdeaRepetitionGuard.php',
            'app/Services/Greplio/ContentIdeas/ContentOpportunityPoolService.php',
            'app/Jobs/Greplio/AnalyzeContentOpportunitiesJob.php',
            'app/Filament/Dashboard/Pages/ContentIdeas.php',
            'tests/Feature/ContentIdeasStep29ATest.php',
            'tests/browser-qa/content-ideas-audit.mjs',
        ];
    }

    private function pretty(mixed $value): string
    {
        return (string) json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
