<?php

namespace App\Console\Commands;

use App\Services\Greplio\ProfileManager\GoogleProfilePlaybookService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Throwable;

/**
 * Step 28A — freeze the Google Profile Optimization Playbook (operator only).
 *
 * The playbook is the structured guidance every location analysis reads. It is
 * refreshed from the bounded official Google sources and frozen as one
 * immutable snapshot; a failed refresh keeps the last known good playbook.
 */
#[Signature('greplio:google-profile-playbook:pin {--refresh : Fetch the official Google sources before freezing} {--dry-run : Show what would be frozen without writing}')]
#[Description('Freeze the structured Google Profile Optimization Playbook used by Google Profile Manager Intelligence.')]
class GreplioGoogleProfilePlaybookPinCommand extends Command
{
    public function handle(GoogleProfilePlaybookService $playbook): int
    {
        $refresh = (bool) $this->option('refresh');

        if ($refresh && ! $playbook->refreshEnabled()) {
            $this->warn('Live refresh is disabled (GREPLIO_GOOGLE_PROFILE_PLAYBOOK_REFRESH_ENABLED=false). Using the bundled structured guidance.');
            $refresh = false;
        }

        if ((bool) $this->option('dry-run')) {
            $summary = $playbook->summary();
            $this->line('dry_run: yes');
            $this->line('version: '.$summary['version']);
            $this->line('sections: '.$summary['sections']);
            $this->line('sources: '.$summary['sources']);
            $this->line('source_status: '.$summary['source_status']);

            return self::SUCCESS;
        }

        try {
            $frozen = $playbook->freeze($refresh);
        } catch (Throwable $exception) {
            $this->error('playbook_freeze_failed: '.$exception->getMessage());

            return self::FAILURE;
        }

        $payload = (array) $frozen->payload;

        $this->line('version: '.$frozen->version);
        $this->line('hash: '.$frozen->hash);
        $this->line('source_status: '.$frozen->source_status);
        $refreshedAt = $frozen->refreshed_at;
        $this->line('refreshed_at: '.(
            $refreshedAt instanceof \DateTimeInterface
                ? $refreshedAt->format(\DateTimeInterface::ATOM)
                : (is_string($refreshedAt) && $refreshedAt !== '' ? $refreshedAt : 'bundled')
        ));
        $this->line('sections: '.count((array) ($payload['sections'] ?? [])));
        $this->line('sources: '.count((array) ($payload['sources'] ?? [])));

        $failures = 0;

        foreach ((array) ($payload['sources'] ?? []) as $source) {
            $ok = (bool) ($source['ok'] ?? false);
            $failures += $ok ? 0 : 1;
            $this->line(sprintf(
                '%s | %s | %s | %s',
                $ok ? 'ok' : 'not-fetched',
                (string) ($source['type'] ?? 'unknown'),
                (string) ($source['http_status'] ?? '-'),
                (string) ($source['url'] ?? ''),
            ));
        }

        $this->line('source_failures: '.$failures);

        return self::SUCCESS;
    }
}
