<?php

namespace App\Console\Commands;

use App\Jobs\SendBusinessRequestEmail;
use App\Models\BusinessRequestRecipient;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('business-manager:send-request-reminders')]
#[Description('Send bounded reminders for unanswered Business AI Manager requests.')]
class SendBusinessRequestReminders extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $limit = max(0, (int) config('services.profile_optimization.request_reminder_limit', 1));

        if ($limit === 0) {
            $this->line('Request reminders are disabled.');

            return self::SUCCESS;
        }

        $sent = 0;
        BusinessRequestRecipient::query()
            ->where('delivery_status', 'pending')
            ->where('email_status', 'sent')
            ->where('reminder_count', '<', $limit)
            ->whereNotNull('email_sent_at')
            ->where('email_sent_at', '<=', now()->subHours(max(1, (int) config('services.profile_optimization.request_reminder_after_hours', 48))))
            ->whereHas('request', fn ($query) => $query->where('status', 'pending')->where('expires_at', '>', now()))
            ->chunkById(100, function ($recipients) use (&$sent): void {
                foreach ($recipients as $recipient) {
                    SendBusinessRequestEmail::dispatch($recipient->getKey(), true)->onQueue('notifications');
                    $sent++;
                }
            });

        $this->line("Queued {$sent} request reminder(s).");

        return self::SUCCESS;
    }
}
