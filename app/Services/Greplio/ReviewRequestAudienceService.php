<?php

namespace App\Services\Greplio;

use App\Constants\LocationStatus;
use App\Constants\ReviewRequestChannel;
use App\Models\Location;
use App\Models\ReviewRequestRecipient;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Step 8A — deterministic review-request audience eligibility.
 *
 * Decides who may be contacted for honest feedback. Consumes persisted
 * recipient/consent/opt-out/cooldown state only. NEVER considers review
 * sentiment, satisfaction, predicted rating, complaint status, or whether a
 * customer is "happy". No AI, no providers, no writes.
 */
class ReviewRequestAudienceService
{
    public const REASON_INVALID_EMAIL = 'invalid_email';

    public const REASON_INVALID_PHONE = 'invalid_phone';

    public const REASON_MISSING_EMAIL_PERMISSION = 'missing_email_permission';

    public const REASON_MISSING_SMS_PERMISSION = 'missing_sms_permission';

    public const REASON_SUPPRESSED = 'suppressed';

    public const REASON_CHANNEL_SUPPRESSED = 'channel_suppressed';

    public const REASON_COOLDOWN = 'cooldown';

    public const REASON_NO_CONTACT = 'no_contact_method';

    public const REASON_GDPR_DELETED = 'gdpr_deleted';

    public const REASON_INACTIVE_LOCATION = 'inactive_location';

    public function cooldownCutoff(?Carbon $now = null): Carbon
    {
        $days = max(1, (int) config('services.greplio.review_request_sending.recipient_cooldown_days', 90));

        return ($now ?? now())->copy()->subDays($days);
    }

    /**
     * @return array<string, mixed>
     */
    public function eligibilityFor(ReviewRequestRecipient $recipient, Location $location, string $channel, ?Carbon $now = null): array
    {
        $now ??= now();
        $base = $this->baseFacts($recipient, $location, $now);
        $reasons = $this->channelReasons($recipient, $channel, $base);
        $otherChannel = $channel === ReviewRequestChannel::EMAIL ? ReviewRequestChannel::SMS : ReviewRequestChannel::EMAIL;

        return [
            'recipient_id' => (int) $recipient->id,
            'channel' => $channel,
            'eligible' => $reasons === [],
            'exclusion_reasons' => $reasons,
            'valid_email' => $base['has_valid_email'],
            'valid_phone' => $base['has_valid_phone'],
            'email_permission_present' => (bool) $recipient->email_consent,
            'sms_permission_present' => (bool) $recipient->sms_consent,
            'suppressed' => $base['suppressed_global'],
            'cooldown_excluded' => $base['cooldown_excluded'],
            'last_review_request_at' => $base['last_request_at'],
            'eligible_email' => $this->channelReasons($recipient, ReviewRequestChannel::EMAIL, $base) === [],
            'eligible_sms' => $this->channelReasons($recipient, ReviewRequestChannel::SMS, $base) === [],
        ];
    }

    public function eligibleFor(ReviewRequestRecipient $recipient, Location $location, string $channel, ?Carbon $now = null): bool
    {
        $now ??= now();

        return $this->channelReasons($recipient, $channel, $this->baseFacts($recipient, $location, $now)) === [];
    }

    /**
     * @return array{has_valid_email: bool, has_valid_phone: bool, suppressed_global: bool, cooldown_excluded: bool, inactive_location: bool, gdpr_deleted: bool, last_request_at: ?Carbon}
     */
    private function baseFacts(ReviewRequestRecipient $recipient, Location $location, Carbon $now): array
    {
        $hasEmail = filled($recipient->email);
        $hasValidEmail = $hasEmail && filter_var($recipient->email, FILTER_VALIDATE_EMAIL) !== false;
        $hasValidPhone = filled($recipient->phone_normalized) && ReviewRequestRecipient::isE164Phone($recipient->phone_normalized);
        $lastRequestAt = $recipient->lastReviewRequestAt();

        return [
            'has_valid_email' => $hasValidEmail,
            'has_valid_phone' => $hasValidPhone,
            'suppressed_global' => $recipient->isSuppressed(),
            'cooldown_excluded' => $lastRequestAt !== null && $lastRequestAt->greaterThanOrEqualTo($this->cooldownCutoff($now)),
            'inactive_location' => $location->status !== LocationStatus::ACTIVE,
            'gdpr_deleted' => $recipient->gdpr_deleted_at !== null,
            'last_request_at' => $lastRequestAt,
        ];
    }

    /**
     * @param  array{has_valid_email: bool, has_valid_phone: bool, suppressed_global: bool, cooldown_excluded: bool, inactive_location: bool, gdpr_deleted: bool, last_request_at: ?Carbon}  $base
     * @return array<int, string>
     */
    private function channelReasons(ReviewRequestRecipient $recipient, string $channel, array $base): array
    {
        $reasons = [];

        if ($base['inactive_location']) {
            $reasons[] = self::REASON_INACTIVE_LOCATION;
        }

        if ($base['gdpr_deleted']) {
            $reasons[] = self::REASON_GDPR_DELETED;
        }

        if ($base['suppressed_global']) {
            $reasons[] = self::REASON_SUPPRESSED;
        } elseif ($recipient->isSuppressed($channel)) {
            $reasons[] = self::REASON_CHANNEL_SUPPRESSED;
        }

        if ($base['cooldown_excluded']) {
            $reasons[] = self::REASON_COOLDOWN;
        }

        if (! $base['has_valid_email'] && ! $base['has_valid_phone']) {
            $reasons[] = self::REASON_NO_CONTACT;
        }

        if ($channel === ReviewRequestChannel::EMAIL) {
            if (! $base['has_valid_email']) {
                $reasons[] = self::REASON_INVALID_EMAIL;
            }

            if (! $recipient->email_consent) {
                $reasons[] = self::REASON_MISSING_EMAIL_PERMISSION;
            }
        }

        if ($channel === ReviewRequestChannel::SMS) {
            if (! $base['has_valid_phone']) {
                $reasons[] = self::REASON_INVALID_PHONE;
            }

            if (! $recipient->sms_consent) {
                $reasons[] = self::REASON_MISSING_SMS_PERMISSION;
            }
        }

        return array_values(array_unique($reasons));
    }

    /**
     * @return array<string, mixed>
     */
    public function countsForLocation(Location $location, ?Carbon $now = null): array
    {
        $recipients = $this->withoutTestData($location->reviewRequestRecipients())->get();
        $counts = $this->emptyCounts();

        foreach ($recipients as $recipient) {
            $email = $this->eligibilityFor($recipient, $location, ReviewRequestChannel::EMAIL, $now);
            $sms = $this->eligibilityFor($recipient, $location, ReviewRequestChannel::SMS, $now);

            $counts['total']++;
            $eligibleAny = false;

            if ($email['valid_email']) {
                $counts['valid_email']++;
            }

            if ($sms['valid_phone']) {
                $counts['valid_phone']++;
            }

            if ($sms['sms_permission_present']) {
                $counts['sms_permission_present']++;
            }

            if ($recipient->isSuppressed()) {
                $counts['suppressed']++;
            }

            if ($email['cooldown_excluded'] || $sms['cooldown_excluded']) {
                $counts['cooldown_excluded']++;
            }

            if (! $email['valid_email'] && ! $sms['valid_phone']) {
                $counts['invalid_contact']++;
            }

            if (! $recipient->email_consent) {
                $counts['missing_email_permission']++;
            }

            if (! $recipient->sms_consent) {
                $counts['missing_sms_permission']++;
            }

            if ($email['eligible']) {
                $counts['eligible_email']++;
                $eligibleAny = true;
            }

            if ($sms['eligible']) {
                $counts['eligible_sms']++;
                $eligibleAny = true;
            }

            if ($eligibleAny) {
                $counts['eligible_any']++;
            }
        }

        return $counts;
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return array<string, mixed>
     */
    public function portfolioCounts(Tenant $tenant, array $locationIds, ?Carbon $now = null): array
    {
        $counts = $this->emptyCounts();

        Location::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('id', $locationIds)
            ->with('reviewRequestRecipients')
            ->get()
            ->each(function (Location $location) use (&$counts, $now): void {
                foreach ($this->countsForLocation($location, $now) as $key => $value) {
                    $counts[$key] += $value;
                }
            });

        return $counts;
    }

    /**
     * @return array<int, int>
     */
    public function eligibleRecipientIds(Location $location, string $channel, ?Carbon $now = null): array
    {
        return $this->withoutTestData($location->reviewRequestRecipients())
            ->get()
            ->filter(fn (ReviewRequestRecipient $recipient): bool => $this->eligibleFor($recipient, $location, $channel, $now))
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    public function audienceRows(Location $location, ?Carbon $now = null): Collection
    {
        return $this->withoutTestData($location->reviewRequestRecipients())
            ->orderBy('id')
            ->get()
            ->map(fn (ReviewRequestRecipient $recipient): array => [
                'recipient_id' => (int) $recipient->id,
                'first_name' => $recipient->first_name,
                'last_name' => $recipient->last_name,
                'email' => $recipient->email,
                'phone_masked' => $this->maskPhone($recipient->phone_normalized ?: $recipient->phone),
                'email_consent' => (bool) $recipient->email_consent,
                'sms_consent' => (bool) $recipient->sms_consent,
                'suppressed' => $recipient->isSuppressed(),
                'last_review_request_at' => $recipient->lastReviewRequestAt(),
                'email_eligibility' => $this->eligibilityFor($recipient, $location, ReviewRequestChannel::EMAIL, $now),
                'sms_eligibility' => $this->eligibilityFor($recipient, $location, ReviewRequestChannel::SMS, $now),
            ])
            ->values();
    }

    /**
     * @return array<string, int>
     */
    private function emptyCounts(): array
    {
        return [
            'total' => 0,
            'valid_email' => 0,
            'valid_phone' => 0,
            'sms_permission_present' => 0,
            'suppressed' => 0,
            'cooldown_excluded' => 0,
            'invalid_contact' => 0,
            'missing_email_permission' => 0,
            'missing_sms_permission' => 0,
            'eligible_email' => 0,
            'eligible_sms' => 0,
            'eligible_any' => 0,
        ];
    }

    private function maskPhone(?string $phone): ?string
    {
        if (! filled($phone)) {
            return null;
        }

        $digits = preg_replace('/\D+/', '', $phone) ?? '';

        if (strlen($digits) <= 4) {
            return '••••';
        }

        return '•••• ••'.substr($digits, -2);
    }

    /**
     * Exclude clearly synthetic test records (metadata.test_data = true) from
     * real customer metrics. Test data may still be evaluated directly via
     * eligibilityFor() in DEV pilots.
     */
    private function withoutTestData(Builder|HasMany $query): Builder|HasMany
    {
        return $query->where(function ($inner): void {
            $inner->whereRaw("JSON_UNQUOTE(JSON_EXTRACT(metadata, '$.test_data')) IS NULL")
                ->orWhereRaw("JSON_UNQUOTE(JSON_EXTRACT(metadata, '$.test_data')) <> 'true'");
        });
    }
}
