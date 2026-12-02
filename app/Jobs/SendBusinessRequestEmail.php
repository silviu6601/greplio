<?php

namespace App\Jobs;

use App\Models\BusinessRequestRecipient;
use App\Models\UserParameter;
use App\Notifications\BusinessRequestNotification;
use App\Services\BusinessManager\BusinessRequestService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class SendBusinessRequestEmail implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var array<int, int> */
    public array $backoff = [60, 300, 900];

    public function __construct(
        public int $recipientId,
        public bool $isReminder = false,
    ) {}

    public function handle(BusinessRequestService $requests): void
    {
        $recipient = BusinessRequestRecipient::query()
            ->with(['request.location', 'user'])
            ->find($this->recipientId);

        if ($recipient === null
            || $recipient->user === null
            || ! $recipient->request->isPending()
            || $recipient->delivery_status !== 'pending'
            || ($this->isReminder && $recipient->reminder_count >= max(0, (int) config('services.profile_optimization.request_reminder_limit', 1)))) {
            return;
        }

        $disabled = UserParameter::query()
            ->where('user_id', $recipient->user_id)
            ->where('name', 'profile_optimization_emails')
            ->where('value', 'disabled')
            ->exists();

        if ($disabled) {
            $recipient->forceFill(['email_status' => 'opted_out'])->save();

            return;
        }

        $delay = $this->quietHoursDelaySeconds($recipient->user_id);

        if ($delay > 0) {
            $recipient->forceFill(['email_status' => 'scheduled'])->save();
            $this->release($delay);

            return;
        }

        $recipient->user->notify(new BusinessRequestNotification(
            $recipient,
            $requests->secureUrl($recipient),
            $this->isReminder,
        ));
        $recipient->forceFill([
            'email_status' => 'sent',
            'email_sent_at' => now(),
            'email_failure' => null,
            'last_reminded_at' => $this->isReminder ? now() : $recipient->last_reminded_at,
            'reminder_count' => $this->isReminder ? $recipient->reminder_count + 1 : $recipient->reminder_count,
        ])->save();
    }

    public function failed(Throwable $exception): void
    {
        BusinessRequestRecipient::query()
            ->whereKey($this->recipientId)
            ->update([
                'email_status' => 'failed',
                'email_failure' => mb_substr($exception->getMessage(), 0, 1000),
            ]);
    }

    private function quietHoursDelaySeconds(int $userId): int
    {
        $start = (int) config('services.profile_optimization.request_email_quiet_start', 20);
        $end = (int) config('services.profile_optimization.request_email_quiet_end', 8);
        $timezone = UserParameter::query()
            ->where('user_id', $userId)
            ->where('name', 'timezone')
            ->value('value') ?: config('app.timezone');
        $now = now($timezone);
        $hour = (int) $now->format('G');
        $quiet = $start < $end
            ? ($hour >= $start && $hour < $end)
            : ($hour >= $start || $hour < $end);

        if (! $quiet) {
            return 0;
        }

        $delivery = $now->copy();

        if ($hour >= $start) {
            $delivery->addDay();
        }

        return max(60, (int) $now->diffInSeconds($delivery->setTime($end, 0)));
    }
}
