<?php

namespace App\Console\Commands\Greplio;

use App\Services\Greplio\Forensics\ReviewReplyLiveArchiveService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

#[Signature('greplio:review-reply-live-archive {--tenant= : Tenant id (required)} {--user= : Target user email (required for --stage=build)} {--stage=build : snapshot-before, snapshot-after or build} {--runtime-file= : JSON file with runtime facts (workers, queued, skipped, retried, elapsed)} {--screenshots=* : Screenshot files to include under ui/}')]
#[Description('Step 25C.0 — snapshot / package the live full-tenant review-reply regeneration for independent review. Read-only for production data; no AI calls, no publication.')]
class GreplioReviewReplyLiveArchiveCommand extends Command
{
    public function handle(ReviewReplyLiveArchiveService $archive): int
    {
        $tenantId = (int) $this->option('tenant');
        $stage = (string) $this->option('stage');
        $email = (string) $this->option('user');

        if ($tenantId <= 0) {
            $this->error('--tenant is required.');

            return self::INVALID;
        }

        if (in_array($stage, ['snapshot-before', 'snapshot-after'], true)) {
            $snapshot = $archive->snapshot($tenantId, str_replace('snapshot-', '', $stage));

            $this->info(json_encode([
                'stage' => $snapshot['stage'],
                'directory' => $snapshot['directory'],
                'total_reviews' => $snapshot['total_reviews'],
            ], JSON_PRETTY_PRINT));

            return self::SUCCESS;
        }

        if ($stage !== 'build') {
            $this->error('--stage must be snapshot-before, snapshot-after or build.');

            return self::INVALID;
        }

        if ($email === '') {
            $this->error('--user is required for --stage=build.');

            return self::INVALID;
        }

        $runtime = [];
        $runtimeFile = (string) $this->option('runtime-file');

        if ($runtimeFile !== '' && File::exists($runtimeFile)) {
            $decoded = json_decode((string) File::get($runtimeFile), true);
            $runtime = is_array($decoded) ? $decoded : [];
        }

        $screenshots = array_values(array_filter(array_map('strval', (array) $this->option('screenshots'))));
        $result = $archive->build($tenantId, $email, $runtime, $screenshots);

        $this->info(json_encode([
            'archive' => $result['archive_path'],
            'files' => $result['file_count'],
            'size' => $result['size_bytes'],
            'sha256' => $result['sha256'],
            'valid' => $result['valid'],
            'secret_scan' => $result['secret_scan']['result'] ?? 'unknown',
            'screenshots' => $result['screenshots_captured'],
            'intelligence_draft_count' => $result['summary']['status']['intelligence_draft_count'] ?? null,
        ], JSON_PRETTY_PRINT));

        return self::SUCCESS;
    }
}
