<?php

namespace App\Services\GrowthReport;

use App\Models\ProspectReport;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;

/** Evidence, snapshot and pages of one report, on the private disk. Never in the public repository. */
class GrowthReportStore
{
    public function disk(): Filesystem
    {
        return Storage::disk('growth_reports');
    }

    public function path(ProspectReport $report, string $file): string
    {
        return "{$report->uuid}/{$file}";
    }

    public function has(ProspectReport $report, string $file = 'report.html'): bool
    {
        return $this->disk()->exists($this->path($report, $file));
    }

    public function get(ProspectReport $report, string $file): ?string
    {
        return $this->has($report, $file) ? $this->disk()->get($this->path($report, $file)) : null;
    }

    /** @return array<string, mixed> */
    public function json(ProspectReport $report, string $file): array
    {
        return json_decode((string) $this->get($report, $file), true) ?: [];
    }

    public function put(ProspectReport $report, string $file, string|array $content): void
    {
        if (is_array($content)) {
            $content = json_encode($content, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
        }
        $this->disk()->put($this->path($report, $file), $content);
    }

    /** A report reused for another visitor keeps the evidence already bought. */
    public function adopt(ProspectReport $from, ProspectReport $to, array $files = ['evidence.json', 'snapshot.json', 'consistency.json', 'evidence.html', 'report.html']): void
    {
        foreach ($files as $file) {
            if ($this->has($from, $file) && ! $this->has($to, $file)) {
                $this->disk()->copy($this->path($from, $file), $this->path($to, $file));
            }
        }
    }

    /** "preparing", "failed" or null when there is nothing to say. */
    public function state(ProspectReport $report): ?string
    {
        return $this->json($report, 'status.json')['state'] ?? null;
    }

    public function mark(ProspectReport $report, ?string $state): void
    {
        $this->put($report, 'status.json', ['state' => $state, 'at' => now()->toIso8601String()]);
    }

    /** Fills the link placeholders for the online page or the offline copy. */
    public function page(ProspectReport $report, string $file, ?string $token): string
    {
        $html = (string) $this->get($report, $file);
        $url = fn (array $query = []): string => $token === null ? '#' : route('prospect-reports.show', ['token' => $token, ...$query]);
        $links = [
            '__REGISTER__' => $token === null ? route('register') : route('prospect-reports.convert', ['token' => $token]),
            '__SERVICE_CHECK__' => $token === null ? '' : route('prospect-reports.service-check', ['token' => $token]),
            '__EVIDENCE__' => $token === null ? '#score-method' : $url(['view' => 'evidence']),
            '__TECHNICAL__' => $url(['detailed' => 1]),
            '__REPORT__' => $url(),
            '__SHARE__' => rawurlencode($token === null ? route('prospect-analysis.index') : $url()),
            '__CSRF__' => $token === null ? '' : (string) csrf_field(),
            '__DOWNLOAD__' => $token === null ? '#' : route('prospect-reports.download', ['token' => $token]),
        ];
        // An offline copy has no session, so its button opens registration directly, and it carries no link
        // to a page that only exists online.
        if ($token === null) {
            $html = (string) preg_replace('/\s*<a href="__(?:EVIDENCE|DOWNLOAD)__[^"]*"[^>]*>.*?<\/a>/s', '', $html);
            $html = (string) preg_replace('/<p class="technical-audit-note">.*?<\/p>/s', '<p class="technical-audit-note">The detailed technical report is in the online version.</p>', $html);
            $html = (string) preg_replace('/<form class="cta-form"[^>]*>.*?<\/form>/s', '<p class="cta-form"><a class="btn btn-on-dark btn-register" href="'.route('register').'">Create my free account</a></p>', $html);
        }

        return strtr($html, $links);
    }

    /** Collected reviews and website text do not outlive the report's access. */
    public function forget(ProspectReport $report): void
    {
        // Who is waiting for this build is only a list of ids, and they still need an answer.
        $waiting = $this->json($report, 'waiting.json');
        $this->disk()->deleteDirectory($report->uuid);
        if ($waiting) {
            $this->put($report, 'waiting.json', $waiting);
        }
    }
}
