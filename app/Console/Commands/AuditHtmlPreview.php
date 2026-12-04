<?php

namespace App\Console\Commands;

use App\Models\ProspectReport;
use Illuminate\Console\Command;

class AuditHtmlPreview extends Command
{
    protected $signature = 'audit:html-preview
        {--report= : Prospect report ID; defaults to the latest completed report}
        {--output= : Output HTML path}';

    protected $description = 'Render a completed audit as a readable DEV-only HTML preview.';

    public function handle(): int
    {
        if (app()->environment('testing')) {
            $this->error('This preview command is unavailable in the test environment.'.PHP_EOL);

            return self::FAILURE;
        }

        $report = $this->option('report')
            ? ProspectReport::query()->findOrFail((int) $this->option('report'))
            : ProspectReport::query()->where('status', 'completed')->latest('observed_at')->first();

        if (! $report instanceof ProspectReport) {
            $this->error('No completed report found.'.PHP_EOL);

            return self::FAILURE;
        }

        $output = (string) ($this->option('output') ?: storage_path('app/private/audit-preview-'.$report->id.'.html'));
        file_put_contents($output, $this->html($report));
        $this->info('Preview written to '.$output);

        return self::SUCCESS;
    }

    private function html(ProspectReport $report): string
    {
        $e = static fn (?string $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $rows = [];

        foreach ((array) $report->opportunities as $opportunity) {
            $rows[] = '<li><strong>'.$e($opportunity['title'] ?? '').'</strong> ('.$e($opportunity['field'] ?? 'unknown').', '.$e($opportunity['action_key'] ?? 'no action').')<br>'
                .'<span>'.$e($opportunity['observed'] ?? '').'</span><br>'
                .'<em>'.$e($opportunity['improvement'] ?? '').'</em><br>'
                .'Evidence: '.$e(implode(', ', (array) ($opportunity['evidence_keys'] ?? []))).'</li>';
        }

        $strengths = collect((array) $report->strengths)->map(static fn ($s): string => '<li>'.$e((string) $s).'</li>')->implode('');
        $limitations = collect((array) $report->limitations)->map(static fn ($s): string => '<li>'.$e((string) $s).'</li>')->implode('');

        return '<!doctype html><meta charset="utf-8"><title>'.$e($report->business_name).' audit</title>'
            .'<body style="font-family:sans-serif;max-width:860px;margin:auto;line-height:1.5">'
            .'<h1>'.$e($report->business_name).'</h1>'
            .'<p><strong>Category:</strong> '.$e($report->category).' &middot; <strong>Status:</strong> '.$e($report->status).' &middot; <strong>AI:</strong> '.$e($report->analysis_status).'</p>'
            .'<h2>Summary</h2><p>'.$e($report->summary).'</p>'
            .'<h2>Strengths</h2><ul>'.$strengths.'</ul>'
            .'<h2>Prepared opportunities</h2><ol>'.implode('', $rows).'</ol>'
            .'<h2>Limitations</h2><ul>'.$limitations.'</ul>'
            .'<p><small>Generated '.now()->toIso8601String().'</small></p></body>';
    }
}
