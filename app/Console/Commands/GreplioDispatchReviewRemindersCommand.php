<?php

namespace App\Console\Commands;

use App\Services\Greplio\ReviewGrowth\ReviewReminderService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

class GreplioDispatchReviewRemindersCommand extends Command
{
    protected $signature = 'greplio:dispatch-review-reminders {--dry-run : Resolve everything but never dispatch} {--at= : Override the reference time (ISO)}';

    protected $description = 'Dispatch due internal review reminders through the canonical notification path.';

    public function handle(ReviewReminderService $reminders): int
    {
        $now = $this->option('at') !== null ? CarbonImmutable::parse((string) $this->option('at')) : CarbonImmutable::now();
        $dryRun = (bool) $this->option('dry-run');
        $results = $reminders->dispatchDue($now, $dryRun);

        if ($results === []) {
            $this->info('No review reminder occurrences are due.');

            return self::SUCCESS;
        }

        $rows = [];

        foreach ($results as $row) {
            $rows[] = [
                'location' => $row['location'],
                'recipient' => $row['recipient'],
                'when' => $row['when'],
                'channels' => implode(' · ', $row['channels']),
                'allowed' => $row['allowed'] ? 'yes' : 'no',
                'skip_reason' => $row['skip_reason'] ?? '—',
                'training_url' => $row['training_url'],
            ];
        }

        $this->table(['Location', 'Recipient', 'When', 'Channels', 'Would notify', 'Skip reason', 'Training'], $rows);
        $this->info($dryRun ? 'DRY RUN — nothing was dispatched.' : 'Dispatched through the canonical notification service.');

        return self::SUCCESS;
    }
}
