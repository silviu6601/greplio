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

    /**
     * @return array{total_rows: int, imported_rows: int, skipped_rows: int, invalid_rows: int, duplicate_rows: int, row_errors: array<int, array<string, mixed>>}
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
            'row_errors' => [],
        ];

        if ($headers !== self::HEADERS) {
            $summary['row_errors'][] = [
                'row' => 1,
                'reason' => 'CSV headers must be: '.implode(',', self::HEADERS),
            ];

            return $summary;
        }

        foreach ($rows as $index => $row) {
            if ($row === [null] || implode('', array_map(fn ($value): string => (string) $value, $row)) === '') {
                continue;
            }

            $summary['total_rows']++;
            $rowNumber = $index + 2;
            $data = array_combine(self::HEADERS, array_pad($row, count(self::HEADERS), null));
            $normalized = $this->normalizeRow($data);
            $validator = Validator::make($normalized, [
                'first_name' => ['nullable', 'string', 'max:255'],
                'last_name' => ['nullable', 'string', 'max:255'],
                'email' => ['nullable', 'email', 'max:255'],
                'phone' => ['nullable', 'string', 'max:40'],
                'email_consent' => ['boolean'],
                'sms_consent' => ['boolean'],
                'channel_preference' => ['nullable', Rule::in(array_keys(ReviewRequestChannelPreference::options()))],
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

            if ($this->duplicateExists($tenant, $location, $normalized)) {
                $summary['duplicate_rows']++;
                $summary['skipped_rows']++;
                $summary['row_errors'][] = [
                    'row' => $rowNumber,
                    'reason' => 'Duplicate recipient.',
                ];

                continue;
            }

            ReviewRequestRecipient::query()->create([
                ...$normalized,
                'tenant_id' => $tenant->id,
                'location_id' => $location->id,
                'source' => $source,
            ]);

            $summary['imported_rows']++;
        }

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
    private function normalizeRow(array $data): array
    {
        return [
            'first_name' => filled($data['first_name'] ?? null) ? trim((string) $data['first_name']) : null,
            'last_name' => filled($data['last_name'] ?? null) ? trim((string) $data['last_name']) : null,
            'email' => filled($data['email'] ?? null) ? mb_strtolower(trim((string) $data['email'])) : null,
            'phone' => filled($data['phone'] ?? null) ? trim((string) $data['phone']) : null,
            'phone_normalized' => filled($data['phone'] ?? null) ? ReviewRequestRecipient::normalizePhone((string) $data['phone']) : null,
            'email_consent' => $this->boolean($data['email_consent'] ?? false),
            'sms_consent' => $this->boolean($data['sms_consent'] ?? false),
            'channel_preference' => filled($data['channel_preference'] ?? null) ? mb_strtolower(trim((string) $data['channel_preference'])) : null,
        ];
    }

    private function boolean(mixed $value): bool
    {
        return in_array(mb_strtolower(trim((string) $value)), ['1', 'true', 'yes', 'y'], true);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function duplicateExists(Tenant $tenant, Location $location, array $data): bool
    {
        return ReviewRequestRecipient::query()
            ->where('tenant_id', $tenant->id)
            ->where('location_id', $location->id)
            ->where(function ($query) use ($data): void {
                if (filled($data['email'] ?? null)) {
                    $query->orWhere('email', $data['email']);
                }

                if (filled($data['phone_normalized'] ?? null)) {
                    $query->orWhere('phone_normalized', $data['phone_normalized']);
                }
            })
            ->exists();
    }
}
