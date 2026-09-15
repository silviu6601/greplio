<?php

namespace App\Services\Greplio\Forensics;

use Illuminate\Support\Facades\File;
use RuntimeException;

/**
 * Step 25C — archive truth for the review-reply forensic package.
 *
 * The Step25B.4 package was published with a stale step label ("Step 25A.2")
 * and a HEAD that was not the HEAD of the code that built the package. This
 * helper is the single source of truth for the package identity:
 *
 * - BENCHMARK_CODE_HEAD: git HEAD when the benchmark shards were produced.
 * - ARCHIVE_GENERATED_AT_HEAD: git HEAD when this ZIP was built (verbatim,
 *   never silently refreshed to "current").
 * - WORKTREE_STATE: branch, dirty flag, changed-file count and a digest of the
 *   uncommitted state.
 *
 * The step name is configuration-driven (one place, used by README, executive
 * summary and MANIFEST) and a package that identifies itself as an older step,
 * or that cannot state the HEAD it was built from, is refused instead of being
 * shipped.
 */
final class ReviewReplyForensicArchiveMetadata
{
    public const DEFAULT_STEP = 'Step25C — Production Review Reply Intelligence (vNext engine wired into production draft generation)';

    /**
     * Written by the forensic benchmark command next to the shards so a
     * package built later can still state which code produced the benchmark.
     */
    public const BENCHMARK_CODE_STATE_FILE = 'benchmark-code-state.json';

    /** Labels that must never be published by a current builder. */
    private const PREVIOUS_STEP_PATTERN = '/^step\s*25[ab]/i';

    public function stepName(): string
    {
        $configured = config('services.greplio.review_reply_archive.step');

        return is_string($configured) && trim($configured) !== ''
            ? trim($configured)
            : self::DEFAULT_STEP;
    }

    /**
     * @return array<string, mixed>
     */
    public function benchmarkCodeState(?string $stateFile = null): array
    {
        $path = $stateFile ?? storage_path('app/greplio/review/private/forensic-step25a2/'.self::BENCHMARK_CODE_STATE_FILE);

        if (! File::exists($path)) {
            return [
                'head' => null,
                'branch' => null,
                'dirty' => null,
                'recorded_at_utc' => null,
                'step' => null,
                'source' => 'not recorded: the benchmark shards predate the benchmark code-state marker',
            ];
        }

        $decoded = json_decode((string) File::get($path), true);

        if (! is_array($decoded)) {
            return [
                'head' => null,
                'branch' => null,
                'dirty' => null,
                'recorded_at_utc' => null,
                'step' => null,
                'source' => 'unreadable benchmark code-state marker',
            ];
        }

        return [
            'head' => $this->stringOrNull($decoded['head'] ?? null),
            'branch' => $this->stringOrNull($decoded['branch'] ?? null),
            'dirty' => is_bool($decoded['dirty'] ?? null) ? $decoded['dirty'] : null,
            'recorded_at_utc' => $this->stringOrNull($decoded['recorded_at_utc'] ?? null),
            'step' => $this->stringOrNull($decoded['step'] ?? null),
            'source' => 'benchmark code-state marker: '.self::BENCHMARK_CODE_STATE_FILE,
        ];
    }

    /**
     * @param  array<string, mixed>  $facts
     * @return array<string, mixed>
     */
    public function truth(array $facts, ?string $benchmarkStateFile = null): array
    {
        $archiveHead = $this->stringOrNull($facts['head'] ?? null);
        $currentHead = trim((string) shell_exec('cd '.escapeshellarg(base_path()).' && git rev-parse HEAD 2>/dev/null')) ?: null;
        $status = (string) ($facts['git_status'] ?? '');
        $changedFiles = array_values(array_filter(preg_split('/\r\n|\r|\n/', trim($status)) ?: []));
        $benchmark = $this->benchmarkCodeState($benchmarkStateFile);

        $worktreeState = [
            'branch' => $this->stringOrNull($facts['branch'] ?? null),
            'dirty' => $changedFiles !== [],
            'changed_files' => count($changedFiles),
            'digest' => $status === '' ? null : hash('sha256', $status),
            'recorded_at_utc' => gmdate('Y-m-d\TH:i:s\Z'),
        ];

        $warnings = [];

        if ($benchmark['head'] === null) {
            $warnings[] = 'BENCHMARK_CODE_HEAD is not recorded for the benchmark shards in this package; the benchmark code revision is unknown.';
        } elseif ($benchmark['head'] !== $archiveHead) {
            $warnings[] = 'BENCHMARK_CODE_HEAD differs from ARCHIVE_GENERATED_AT_HEAD: the package was built from code that changed after the benchmark ran.';
        }

        if ($archiveHead !== null && $currentHead !== null && $archiveHead !== $currentHead) {
            $warnings[] = 'ARCHIVE_GENERATED_AT_HEAD differs from the current repository HEAD; the package was built from a changed worktree.';
        }

        return [
            'step' => $this->stepName(),
            'generated_at_utc' => gmdate('Y-m-d\TH:i:s\Z'),
            'benchmark_code_head' => $benchmark['head'],
            'benchmark_code_branch' => $benchmark['branch'],
            'benchmark_code_state_source' => $benchmark['source'],
            'benchmark_recorded_at_utc' => $benchmark['recorded_at_utc'],
            'archive_generated_at_head' => $archiveHead,
            'current_git_head' => $currentHead,
            'worktree_state' => $worktreeState,
            'warnings' => $warnings,
        ];
    }

    /**
     * @param  array<string, mixed>  $truth
     */
    public function assertTruthful(array $truth): void
    {
        $step = (string) ($truth['step'] ?? '');

        if (trim($step) === '') {
            throw new RuntimeException('Forensic archive refused: the package does not state the step it belongs to.');
        }

        if (preg_match(self::PREVIOUS_STEP_PATTERN, $step) === 1) {
            throw new RuntimeException("Forensic archive refused: '{$step}' is a previous-step label and must not be used for a current package.");
        }

        if (blank($truth['archive_generated_at_head'] ?? null)) {
            throw new RuntimeException('Forensic archive refused: ARCHIVE_GENERATED_AT_HEAD is unknown, so the package cannot state which code built it.');
        }

        if (blank(data_get($truth, 'worktree_state.digest')) && data_get($truth, 'worktree_state.dirty') === false) {
            throw new RuntimeException('Forensic archive refused: WORKTREE_STATE was not recorded.');
        }
    }

    /**
     * Human-readable block shared by README.md and executive-summary.md.
     *
     * @param  array<string, mixed>  $truth
     * @return array<int, string>
     */
    public function describe(array $truth): array
    {
        $worktree = (array) ($truth['worktree_state'] ?? []);

        return [
            '- Step: **'.$truth['step'].'**',
            '- BENCHMARK_CODE_HEAD: `'.($truth['benchmark_code_head'] ?? 'unknown').'`'.($truth['benchmark_code_head'] === null ? ' ('.$truth['benchmark_code_state_source'].')' : ''),
            '- ARCHIVE_GENERATED_AT_HEAD: `'.$truth['archive_generated_at_head'].'`',
            '- WORKTREE_STATE: '.($worktree['dirty'] ? 'dirty' : 'clean').' ('.$worktree['changed_files'].' changed files'.(blank($worktree['digest']) ? '' : ', digest '.substr((string) $worktree['digest'], 0, 12)).') on branch `'.($worktree['branch'] ?? 'unknown').'`',
            '- Archive generated (UTC): '.$truth['generated_at_utc'],
        ];
    }

    /**
     * The benchmark command records this next to the shards it writes.
     *
     * @return array<string, mixed>
     */
    public function benchmarkCodeStatePayload(): array
    {
        $status = (string) shell_exec('cd '.escapeshellarg(base_path()).' && git status --short 2>/dev/null');

        return [
            'step' => $this->stepName(),
            'head' => trim((string) shell_exec('cd '.escapeshellarg(base_path()).' && git rev-parse HEAD 2>/dev/null')) ?: null,
            'branch' => trim((string) shell_exec('cd '.escapeshellarg(base_path()).' && git branch --show-current 2>/dev/null')) ?: null,
            'dirty' => trim($status) !== '',
            'changed_files' => count(array_filter(preg_split('/\r\n|\r|\n/', trim($status)) ?: [])),
            'recorded_at_utc' => gmdate('Y-m-d\TH:i:s\Z'),
        ];
    }

    private function stringOrNull(mixed $value): ?string
    {
        $value = is_scalar($value) ? trim((string) $value) : '';

        return $value === '' ? null : $value;
    }
}
