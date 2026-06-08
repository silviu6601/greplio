<?php

namespace App\Services\Greplio;

use App\Models\ReviewRequestRecipient;

class ReviewRequestOptOutService
{
    public function optOutEmailByToken(string $token): ?ReviewRequestRecipient
    {
        $recipient = ReviewRequestRecipient::query()
            ->where('unsubscribe_token', $token)
            ->first();

        if ($recipient === null) {
            return null;
        }

        $this->markEmailOptedOut($recipient, 'email_unsubscribe');

        return $recipient;
    }

    public function processSmsStop(string $phone, ?int $tenantId = null): int
    {
        $normalizedPhone = ReviewRequestRecipient::normalizePhone($phone);

        if (! filled($normalizedPhone)) {
            return 0;
        }

        $recipients = ReviewRequestRecipient::query()
            ->when($tenantId !== null, fn ($query) => $query->where('tenant_id', $tenantId))
            ->where('phone_normalized', $normalizedPhone)
            ->get();

        $recipients->each(fn (ReviewRequestRecipient $recipient) => $this->markSmsOptedOut($recipient, 'sms_stop'));

        return $recipients->count();
    }

    public function markEmailOptedOut(ReviewRequestRecipient $recipient, string $reason): void
    {
        $recipient->update([
            'email_opted_out_at' => $recipient->email_opted_out_at ?? now(),
            'opted_out_at' => $recipient->opted_out_at ?? now(),
            'opt_out_reason' => $reason,
        ]);
    }

    public function markSmsOptedOut(ReviewRequestRecipient $recipient, string $reason): void
    {
        $recipient->update([
            'sms_opted_out_at' => $recipient->sms_opted_out_at ?? now(),
            'opted_out_at' => $recipient->opted_out_at ?? now(),
            'opt_out_reason' => $reason,
        ]);
    }
}
