<?php

namespace App\Console\Commands;

use App\Models\ProspectReport;
use App\Services\ProfileOptimization\Score\Assessment\ProfileAssessment;
use App\Services\ProfileOptimization\Score\Assessment\ProfileAssessmentPresentation;
use App\Services\ProfileOptimization\Score\Assessment\ProfileObservationCollector;
use App\Services\ProfileOptimization\Score\ProfileScoreEvidence;
use Illuminate\Console\Command;

class AssessBusinessProfile extends Command
{
    protected $signature = 'profile-score:assess {report : Report UUID} {--facts= : Supplement JSON} {--previous= : Retained 1.3 evaluation JSON} {--collected= : Public collection JSON for this business} {--website= : Website observations JSON for this business}
        {--scope=public : public or connected}
        {--ai= : Validated AI task outputs JSON} {--out= : Output file}';

    protected $description = 'Run the proposed assessment standard on retained evidence. Writes JSON only; the report is not changed.';

    public function handle(ProfileScoreEvidence $evidence, ProfileObservationCollector $collector, ProfileAssessment $assessment, ProfileAssessmentPresentation $presentation): int
    {
        $read = fn (?string $path): array => $path ? json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR) : [];
        $report = ProspectReport::query()->where('uuid', $this->argument('report'))->firstOrFail();
        $facts = [...$evidence->factsFromReport($report), ...($read($this->option('facts'))['facts'] ?? [])];

        $previous = [];
        foreach ($read($this->option('previous'))['records'] ?? [] as $record) {
            $previous["{$record['category_id']}.{$record['check_id']}"] = ['state' => $record['state'], 'explanation' => $record['explanation'], 'evidence' => $record['source_evidence'],
                'source' => $record['ai_execution_id'] || str_starts_with($record['basis'], 'ai') ? 'ai' : 'deterministic',
                ...($record['maximum_assessed_points'] > 0 ? ['ratio' => $record['earned_points'] / $record['maximum_assessed_points']] : [])];
        }
        $previous = $previous ?: $evidence->requireConfirmation($evidence->results($facts), $facts);

        $result = $assessment->assess([
            'report_id' => $report->uuid, 'place_id' => $report->place_id, 'cid' => $report->cid, 'address' => $facts['address'],
            'category' => $facts['category'], 'vertical' => $assessment->vertical($facts['category']),
        ], $collector->collect($facts, $previous, [...$read($this->option('collected')), 'web' => $read($this->option('website'))], $read($this->option('ai'))['tasks'] ?? []), now()->toIso8601String(), $this->option('scope'));
        $result['rows'] = $presentation->rows($result);
        $json = json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $this->option('out') ? file_put_contents($this->option('out'), $json) : $this->line($json);

        $overall = $result['overall'];
        $this->info(sprintf('%s overall %s score=%s coverage=%.2f availability=%.2f', $result['scope'], $overall['status'], $overall['display'] ?? '-', $overall['coverage'], $result['full_availability']));
        foreach ($result['categories'] as $key => $category) {
            $this->line(sprintf('%-12s %-22s score=%s coverage=%.1f', $key, $category['status'], $category['display'] ?? '-', $category['coverage'] ?? 0));
        }

        return self::SUCCESS;
    }
}
