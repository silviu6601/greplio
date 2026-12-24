<?php

namespace App\Console\Commands;

use App\Models\ProspectReport;
use App\Services\ProfileOptimization\Score\ProfileScoreAiAssessor;
use App\Services\ProfileOptimization\Score\ProfileScoreEngine;
use App\Services\ProfileOptimization\Score\ProfileScoreEvidence;
use Illuminate\Console\Command;

class EvaluateProfileScore extends Command
{
    protected $signature = 'profile-score:evaluate {report : report uuid} {--out= : JSON output path} {--ai : run the qualitative AI assessment} {--assessment= : reuse a stored assessment JSON} {--facts= : JSON of additional facts with provenance} {--photo-review= : stored photo review JSON}';

    protected $description = 'Evaluate the proposed Profile Optimization Score for a retained report. Writes JSON only; the report is not changed.';

    public function handle(ProfileScoreEvidence $evidence, ProfileScoreEngine $engine, ProfileScoreAiAssessor $assessor): int
    {
        $report = ProspectReport::query()->where('uuid', $this->argument('report'))->firstOrFail();
        $facts = $evidence->factsFromReport($report);
        $supplement = $this->option('facts') ? json_decode((string) file_get_contents($this->option('facts')), true, 512, JSON_THROW_ON_ERROR) : [];
        $facts = [...$facts, ...($supplement['facts'] ?? [])];
        $ai = match (true) {
            (bool) $this->option('assessment') => json_decode((string) file_get_contents($this->option('assessment')), true, 512, JSON_THROW_ON_ERROR),
            (bool) $this->option('ai') => $assessor->assess($facts),
            default => null,
        };
        $results = $evidence->results($facts);

        foreach ($ai['validated'] ?? array_fill_keys($assessor->checkIds(), ['state' => 'UNKNOWN', 'explanation' => 'AI assessment not run.', 'evidence' => [], 'source' => 'ai']) as $id => $result) {
            $results[$id] = $result;
        }

        $photos = $this->option('photo-review') ? json_decode((string) file_get_contents($this->option('photo-review')), true, 512, JSON_THROW_ON_ERROR) : null;
        $results = [...$results, ...($photos['validated'] ?? [])];
        $results = $evidence->requireConfirmation($results, $facts);
        $score = $engine->score($results, filled($facts['listing_id']));
        $opportunities = $evidence->opportunities($facts, $results, $score);
        $records = [];
        foreach ($score['categories'] as $categoryKey => $category) {
            foreach ($category['checks'] as $checkKey => $check) {
                $rule = config("profile_score.categories.{$categoryKey}.checks.{$checkKey}");
                $records[] = [
                    'report_id' => $facts['report_id'], 'listing_id' => $facts['listing_id'], 'category_id' => $categoryKey, 'check_id' => $checkKey,
                    'applicable' => $check['state'] !== 'NOT_APPLICABLE', 'state' => $check['state'], 'weight' => $check['weight'],
                    'earned_points' => $check['earned_points'], 'maximum_assessed_points' => $check['maximum_assessed_points'],
                    'source_evidence' => $check['evidence'] ?? [], 'basis' => $rule['basis'], 'sources' => $rule['sources'],
                    'observed_at' => $facts['observed_at'], 'evidence_scope' => $check['scope'] ?? $facts['mode'],
                    'ai_execution_id' => ($check['source'] ?? null) === 'ai' ? ($ai['execution_id'] ?? null) : null,
                    'explanation' => $check['explanation'] ?? '', 'suggested_action' => in_array($check['state'], ['FAIL', 'PARTIAL'], true) ? $rule['pass'] : null,
                    'owner_confirmation_required' => $check['owner_confirmation'] ?? false, 'standard_version' => $score['standard_version'],
                ];
            }
            unset($score['categories'][$categoryKey]['checks']);
        }
        $flags = $evidence->flags($facts, $results);
        $output = [
            ...$score, 'priorities' => $engine->priorities($score, $flags), 'evaluated_at' => now()->toIso8601String(), 'report_id' => $facts['report_id'], 'listing_id' => $facts['listing_id'],
            'evidence_mode' => $facts['mode'], 'evidence_observed_at' => $facts['observed_at'],
            'flags' => $flags, 'opportunities' => $opportunities, 'display_name' => $evidence->displayName($facts), 'prepared' => $evidence->prepared($facts), 'competitor_benchmark' => $evidence->competitors($facts),
            'supplement' => $supplement, 'records' => $records, 'ai_execution' => $ai, 'photo_review' => $photos,
        ];
        $json = json_encode($output, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $this->option('out') ? file_put_contents($this->option('out'), $json) : $this->line($json);

        foreach ($score['categories'] as $key => $category) {
            $this->line(sprintf('%-12s %-22s score=%s coverage=%s', $key, $category['status'], $category['display'] ?? '-', round((float) $category['coverage'], 1)));
        }
        $this->info(sprintf('overall %s score=%s coverage=%.2f provisional=%.2f', $score['overall']['status'], $score['overall']['display'] ?? '-', $score['overall']['coverage'], $score['overall']['provisional_internal']));

        return self::SUCCESS;
    }
}
