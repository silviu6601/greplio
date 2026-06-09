<?php

namespace App\Services\Greplio;

use App\Constants\ReviewRequestChannelPreference;
use App\Constants\ReviewRequestRecipientSource;
use App\Models\Location;
use App\Models\ReviewRequestRecipient;
use App\Models\Tenant;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class ReviewRequestRecipientImportService
{
    private const HEADERS = [
        'first_name',
        'last_name',
        'email',
        'phone',
        'email_consent',
        'sms_consent',
        'channel_preference',
    ];

    private const EXTENDED_HEADERS = [
        ...self::HEADERS,
        'consent_source',
        'consented_at',
        'consent_note',
    ];

    /**
     * @return array{total_rows: int, imported_rows: int, skipped_rows: int, invalid_rows: int, duplicate_rows: int, recipient_ids: array<int, int>, row_errors: array<int, array<string, mixed>>}
     */
    public function import(Tenant $tenant, Location $location, string $csvContent, string $source = ReviewRequestRecipientSource::CSV): array
    {
        if ($location->tenant_id !== $tenant->id) {
            throw new \InvalidArgumentException('Location does not belong to tenant.');
        }

        $rows = $this->rows($csvContent);
        $headers = array_shift($rows) ?? [];
        $summary = [
            'total_rows' => 0,
            'imported_rows' => 0,
            'skipped_rows' => 0,
            'invalid_rows' => 0,
            'duplicate_rows' => 0,
            'recipient_ids' => [],
            'row_errors' => [],
        ];

        if (! in_array($headers, [self::HEADERS, self::EXTENDED_HEADERS], true)) {
            $summary['row_errors'][] = [
                'row' => 1,
                'reason' => 'CSV headers must be: '.implode(',', self::EXTENDED_HEADERS),
            ];

            return $summary;
        }

        $expectedHeaders = $headers;
        $importedAt = now();
        $seenIdentities = [];

        foreach ($rows as $index => $row) {
            if ($row === [null] || implode('', array_map(fn ($value): string => (string) $value, $row)) === '') {
                continue;
            }

            $summary['total_rows']++;
            $rowNumber = $index + 2;
            $data = array_combine($expectedHeaders, array_pad($row, count($expectedHeaders), null));
            $normalized = $this->normalizeRow($data, $importedAt);
            $validator = Validator::make($normalized, [
                'first_name' => ['nullable', 'string', 'max:255'],
                'last_name' => ['nullable', 'string', 'max:255'],
                'email' => ['nullable', 'email', 'max:255'],
                'phone' => ['nullable', 'string', 'max:40'],
                'email_consent' => ['boolean'],
                'sms_consent' => ['boolean'],
                'channel_preference' => ['nullable', Rule::in(array_keys(ReviewRequestChannelPreference::options()))],
                'consent_source' => ['nullable', 'string', 'max:255'],
                'consented_at' => ['nullable', 'date'],
                'consent_note' => ['nullable', 'string'],
            ]);

            if (! filled($normalized['email']) && ! filled($normalized['phone'])) {
                $validator->after(fn ($validator) => $validator->errors()->add('contact', 'At least one contact method is required.'));
            }

            if ($validator->fails()) {
                $summary['invalid_rows']++;
                $summary['skipped_rows']++;
                $summary['row_errors'][] = [
                    'row' => $rowNumber,
                    'reason' => implode(' ', $validator->errors()->all()),
                ];

                continue;
            }

            $identity = $this->rowIdentity($normalized);

            if ($identity !== null && in_array($identity, $seenIdentities, true)) {
                $summary['duplicate_rows']++;
                $summary['skipped_rows']++;
                $summary['row_errors'][] = [
                    'row' => $rowNumber,
                    'reason' => str_starts_with($identity, 'email:')
                        ? 'Duplicate email in this CSV.'
                        : 'Duplicate phone in this CSV.',
                ];

                continue;
            }

            if ($identity !== null) {
                $seenIdentities[] = $identity;
            }

            $recipient = $this->findExistingRecipient($tenant, $location, $normalized);

            if ($recipient === null) {
                $recipient = ReviewRequestRecipient::query()->create([
                    ...$normalized,
                    'tenant_id' => $tenant->id,
                    'location_id' => $location->id,
                    'source' => $source,
                ]);
            } else {
                $recipient->fill($this->mergeableRecipientData($recipient, $normalized));
                $recipient->save();
            }

            $summary['imported_rows']++;
            $summary['recipient_ids'][] = $recipient->id;
        }

        $summary['recipient_ids'] = array_values(array_unique($summary['recipient_ids']));

        return $summary;
    }

    /**
     * @return array<int, array<int, string|null>>
     */
    private function rows(string $csvContent): array
    {
        $handle = fopen('php://temp', 'r+');
        fwrite($handle, $csvContent);
        rewind($handle);

        $rows = [];
        while (($row = fgetcsv($handle)) !== false) {
            $rows[] = array_map(fn ($value): ?string => $value === null ? null : trim((string) $value), $row);
        }

        fclose($handle);

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function normalizeRow(array $data, \DateTimeInterface $importedAt): array
    {
        $emailConsent = $this->boolean($data['email_consent'] ?? false);
        $smsConsent = $this->boolean($data['sms_consent'] ?? false);

        return [
            'first_name' => filled($data['first_name'] ?? null) ? trim((string) $data['first_name']) : null,
            'last_name' => filled($data['last_name'] ?? null) ? trim((string) $data['last_name']) : null,
            'email' => filled($data['email'] ?? null) ? mb_strtolower(trim((string) $data['email'])) : null,
            'phone' => filled($data['phone'] ?? null) ? trim((string) $data['phone']) : null,
            'phone_normalized' => filled($data['phone'] ?? null) ? ReviewRequestRecipient::normalizePhone((string) $data['phone']) : null,
            'email_consent' => $emailConsent,
            'sms_consent' => $smsConsent,
            'channel_preference' => filled($data['channel_preference'] ?? null) ? mb_strtolower(trim((string) $data['channel_preference'])) : null,
            'consent_source' => filled($data['consent_source'] ?? null) ? trim((string) $data['consent_source']) : ReviewRequestRecipientSource::CSV,
            'consented_at' => filled($data['consented_at'] ?? null)
                ? trim((string) $data['consented_at'])
                : (($emailConsent || $smsConsent) ? $importedAt : null),
            'consent_note' => filled($data['consent_note'] ?? null) ? trim((string) $data['consent_note']) : null,
        ];
    }

    private function boolean(mixed $value): bool
    {
        return in_array(mb_strtolower(trim((string) $value)), ['1', 'true', 'yes', 'y'], true);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function rowIdentity(array $data): ?string
    {
        if (filled($data['email'] ?? null)) {
            return 'email:'.$data['email'];
        }

        if (filled($data['phone_normalized'] ?? null)) {
            return 'phone:'.$data['phone_normalized'];
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function findExistingRecipient(Tenant $tenant, Location $location, array $data): ?ReviewRequestRecipient
    {
        if (filled($data['email'] ?? null)) {
            $recipient = ReviewRequestRecipient::query()
                ->where('tenant_id', $tenant->id)
                ->where('location_id', $location->id)
                ->where('email', $data['email'])
                ->first();

            if ($recipient !== null) {
                return $recipient;
            }
        }

        if (filled($data['phone_normalized'] ?? null)) {
            return ReviewRequestRecipient::query()
                ->where('tenant_id', $tenant->id)
                ->where('location_id', $location->id)
                ->where('phone_normalized', $data['phone_normalized'])
                ->first();
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $normalized
     * @return array<string, mixed>
     */
    private function mergeableRecipientData(ReviewRequestRecipient $recipient, array $normalized): array
    {
        $data = [];

        foreach (['email', 'phone', 'phone_normalized'] as $identityField) {
            if (! filled($recipient->{$identityField}) && filled($normalized[$identityField] ?? null)) {
                $data[$identityField] = $normalized[$identityField];
            }
        }

        foreach (['first_name', 'last_name', 'channel_preference', 'consent_source', 'consented_at', 'consent_note'] as $field) {
            if (! filled($recipient->{$field}) && filled($normalized[$field] ?? null)) {
                $data[$field] = $normalized[$field];
            }
        }

        if (! $recipient->email_consent && ($normalized['email_consent'] ?? false)) {
            $data['email_consent'] = true;
        }

        if (! $recipient->sms_consent && ($normalized['sms_consent'] ?? false)) {
            $data['sms_consent'] = true;
        }

        return $data;
    }
}
