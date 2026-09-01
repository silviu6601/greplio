<?php

namespace App\Services\Greplio\DataHub;

use App\Constants\CustomerPermissionState;
use App\Constants\CustomerVisitEventStatus;
use App\Constants\CustomerVisitEventType;
use App\Constants\LocationStatus;
use App\Constants\ReviewRequestRecipientSource;
use App\Models\CustomerDataConnection;
use App\Models\CustomerVisitEvent;
use App\Models\Location;
use App\Models\ReviewRequestRecipient;
use App\Models\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Step 9A — canonical customer/visit ingestion pipeline.
 *
 * INGESTION → normalize → validate location → preserve permission →
 * idempotent event → canonical recipient. Eligibility is NOT computed here;
 * ReviewRequestAudienceService remains the single authority. Deterministic,
 * no AI, no provider calls, no sends.
 */
class CustomerVisitIngestionService
{
    /**
     * Explicitly rejected sensitive fields. The ingestion API refuses to
     * persist clinical, financial, purchase-content, or medical details.
     */
    private const REJECTED_SENSITIVE_KEYS = [
        'appointment_notes',
        'clinical_notes',
        'clinical_details',
        'diagnosis',
        'treatment',
        'prescription',
        'medical',
        'health',
        'health_condition',
        'purchase_items',
        'order_items',
        'itemized',
        'line_items',
        'amount',
        'price',
        'total',
        'payment',
        'financial',
        'card',
        'ssn',
        'tax_id',
        'insurance',
    ];

    public function __construct(
        private readonly CustomerContactNormalizer $normalizer,
    ) {}

    /**
     * @param  array<int, array<string, mixed>>  $events
     * @return array<string, mixed>
     */
    public function ingestBatch(Tenant $tenant, CustomerDataConnection $connection, array $events, bool $testData = false): array
    {
        $summary = [
            'total' => 0,
            'accepted' => 0,
            'duplicate' => 0,
            'invalid' => 0,
            'unresolved_location' => 0,
            'ineligible' => 0,
            'recipients_created' => 0,
            'recipients_updated' => 0,
            'rows' => [],
        ];

        $connection->touchLastUsed();

        foreach ($events as $index => $event) {
            $result = $this->ingestSingle($tenant, $connection, $event, $testData);
            $summary['total']++;
            $summary['rows'][] = $result;

            match ($result['status']) {
                CustomerVisitEventStatus::ACCEPTED => $summary['accepted']++,
                CustomerVisitEventStatus::DUPLICATE => $summary['duplicate']++,
                CustomerVisitEventStatus::INVALID => $summary['invalid']++,
                CustomerVisitEventStatus::UNRESOLVED_LOCATION => $summary['unresolved_location']++,
                default => null,
            };

            if ($result['status'] === CustomerVisitEventStatus::ACCEPTED && ! $result['recipient_materialized']) {
                $summary['ineligible']++;
            }

            if ($result['recipient_created']) {
                $summary['recipients_created']++;
            }

            if ($result['recipient_updated']) {
                $summary['recipients_updated']++;
            }
        }

        $connection->recordIngestion($summary);

        return $summary;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function ingestSingle(Tenant $tenant, CustomerDataConnection $connection, array $payload, bool $testData = false): array
    {
        $base = [
            'row_index' => $payload['row_index'] ?? null,
            'external_event_id' => $payload['external_event_id'] ?? null,
            'status' => CustomerVisitEventStatus::ACCEPTED,
            'event_id' => null,
            'recipient_id' => null,
            'recipient_materialized' => false,
            'recipient_created' => false,
            'recipient_updated' => false,
            'errors' => [],
        ];

        $validation = $this->validatePayload($payload);
        if (! $validation['valid']) {
            return $this->storeRejected($tenant, $connection, $payload, CustomerVisitEventStatus::INVALID, $validation['errors'], $testData, $base);
        }

        $location = $this->resolveLocation($tenant, $connection, $payload);
        if ($location === null) {
            return $this->storeRejected($tenant, $connection, $payload, CustomerVisitEventStatus::UNRESOLVED_LOCATION, ['location' => 'No matching authorized location for this event.'], $testData, $base);
        }

        $eventType = (string) $payload['event_type'];
        $externalEventId = (string) $payload['external_event_id'];
        $idempotencyKey = $this->idempotencyKey($connection, $externalEventId);

        $existing = CustomerVisitEvent::query()
            ->where('tenant_id', $tenant->id)
            ->where('idempotency_key', $idempotencyKey)
            ->first();

        if ($existing !== null) {
            $base['status'] = CustomerVisitEventStatus::DUPLICATE;
            $base['event_id'] = (int) $existing->id;
            $base['recipient_id'] = $existing->recipient_id === null ? null : (int) $existing->recipient_id;
            $base['recipient_materialized'] = $existing->recipient_id !== null;

            return $base;
        }

        $email = $this->normalizer->normalizeEmail($payload['email'] ?? null);
        $phone = $this->normalizer->normalizePhone($payload['phone'] ?? null);

        $event = CustomerVisitEvent::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'connection_id' => $connection->id,
            'source_type' => $connection->source_type,
            'source_connection_id' => $payload['source_connection_id'] ?? $connection->id,
            'external_event_id' => $externalEventId,
            'idempotency_key' => $idempotencyKey,
            'event_type' => $eventType,
            'customer_external_id' => filled($payload['customer_external_id'] ?? null) ? (string) $payload['customer_external_id'] : null,
            'first_name' => filled($payload['first_name'] ?? null) ? trim((string) $payload['first_name']) : null,
            'last_name' => filled($payload['last_name'] ?? null) ? trim((string) $payload['last_name']) : null,
            'email' => $email,
            'phone_normalized' => $phone,
            'occurred_at' => $this->parseDate($payload['occurred_at'] ?? null),
            'language' => filled($payload['language'] ?? null) ? mb_substr(trim((string) $payload['language']), 0, 10) : null,
            'email_permission_state' => (string) $payload['email_permission_state'],
            'sms_permission_state' => (string) $payload['sms_permission_state'],
            'permission_source' => filled($payload['permission_source'] ?? null) ? mb_substr(trim((string) $payload['permission_source']), 0, 255) : null,
            'permission_captured_at' => $this->parseDate($payload['permission_captured_at'] ?? null),
            'status' => CustomerVisitEventStatus::ACCEPTED,
            'test_data' => $testData,
            'metadata' => $this->safeMetadata($payload['metadata'] ?? []),
            'ingested_at' => now(),
        ]);

        $base['event_id'] = (int) $event->id;

        if ($email === null && $phone === null) {
            return $base;
        }

        $materialized = $this->materializeRecipient($tenant, $location, [
            'customer_external_id' => $payload['customer_external_id'] ?? null,
            'first_name' => $payload['first_name'] ?? null,
            'last_name' => $payload['last_name'] ?? null,
            'email' => $email,
            'phone' => $phone,
            'language' => $payload['language'] ?? null,
            'email_permission_state' => $payload['email_permission_state'],
            'sms_permission_state' => $payload['sms_permission_state'],
            'permission_source' => $payload['permission_source'] ?? null,
            'permission_captured_at' => $payload['permission_captured_at'] ?? null,
            'occurred_at' => $payload['occurred_at'] ?? null,
        ], [
            'source' => ReviewRequestRecipientSource::API,
            'source_type' => $connection->source_type,
            'source_connection_id' => $connection->id,
            'external_event_id' => $externalEventId,
            'test_data' => $testData,
        ]);

        $event->update(['recipient_id' => $materialized['recipient']->id]);
        $base['recipient_id'] = (int) $materialized['recipient']->id;
        $base['recipient_materialized'] = true;
        $base['recipient_created'] = $materialized['created'];
        $base['recipient_updated'] = $materialized['updated'];

        return $base;
    }

    /**
     * Create or update the canonical ReviewRequestRecipient for a resolved
     * event. Suppression is NEVER cleared here. Consent is only granted from
     * explicit source evidence and never manufactured.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $provenance
     * @return array{recipient: ReviewRequestRecipient, created: bool, updated: bool}
     */
    public function materializeRecipient(Tenant $tenant, Location $location, array $data, array $provenance): array
    {
        $email = $this->normalizer->normalizeEmail($data['email'] ?? null);
        $phone = $this->normalizer->normalizePhone($data['phone'] ?? null);

        $recipient = null;
        if ($email !== null) {
            $recipient = ReviewRequestRecipient::query()
                ->where('tenant_id', $tenant->id)
                ->where(function ($query) use ($email): void {
                    $query->where('email', $email)->orWhere(function ($or) use ($email): void {
                        $or->whereNull('email')->where('phone_normalized', $email);
                    });
                })
                ->first();
        }

        if ($recipient === null && $phone !== null) {
            $recipient = ReviewRequestRecipient::query()
                ->where('tenant_id', $tenant->id)
                ->where('phone_normalized', $phone)
                ->first();
        }

        $created = $recipient === null;
        $updated = false;

        if ($recipient === null) {
            $recipient = new ReviewRequestRecipient;
            $recipient->tenant_id = $tenant->id;
            $recipient->location_id = $location->id;
            $recipient->source = ReviewRequestRecipientSource::API;
            $recipient->unsubscribe_token = Str::random(64);
        }

        $changes = [];

        if (filled($data['first_name'] ?? null) && ! filled($recipient->first_name)) {
            $changes['first_name'] = trim((string) $data['first_name']);
        }
        if (filled($data['last_name'] ?? null) && ! filled($recipient->last_name)) {
            $changes['last_name'] = trim((string) $data['last_name']);
        }
        if ($email !== null && ! filled($recipient->email)) {
            $changes['email'] = $email;
        }
        if ($phone !== null && ! filled($recipient->phone)) {
            $changes['phone'] = $phone;
        }
        if (filled($data['language'] ?? null)) {
            $changes['metadata'] = [
                ...($recipient->metadata ?? []),
                'language' => mb_substr(trim((string) $data['language']), 0, 10),
            ];
        }

        $emailGranted = $this->granted($data['email_permission_state'] ?? CustomerPermissionState::NOT_PROVIDED);
        $emailDenied = $this->denied($data['email_permission_state'] ?? CustomerPermissionState::NOT_PROVIDED);
        if ($emailGranted && $recipient->email_opted_out_at === null && $recipient->opted_out_at === null) {
            if (! $recipient->email_consent) {
                $changes['email_consent'] = true;
                $changes['consented_at'] = $this->parseDate($data['permission_captured_at'] ?? null) ?? now();
                $changes['consent_source'] = filled($data['permission_source'] ?? null) ? (string) $data['permission_source'] : 'api';
            }
        } elseif ($emailDenied) {
            $changes['email_consent'] = false;
        }

        $smsGranted = $this->granted($data['sms_permission_state'] ?? CustomerPermissionState::NOT_PROVIDED);
        $smsDenied = $this->denied($data['sms_permission_state'] ?? CustomerPermissionState::NOT_PROVIDED);
        if ($smsGranted && $recipient->sms_opted_out_at === null && $recipient->opted_out_at === null) {
            if (! $recipient->sms_consent) {
                $changes['sms_consent'] = true;
            }
        } elseif ($smsDenied) {
            $changes['sms_consent'] = false;
        }

        $provenanceMetadata = $recipient->metadata ?? [];
        $provenanceMetadata['last_event'] = [
            'external_event_id' => $provenance['external_event_id'] ?? null,
            'source_type' => $provenance['source_type'] ?? null,
            'source_connection_id' => $provenance['source_connection_id'] ?? null,
            'occurred_at' => $this->parseDate($data['occurred_at'] ?? null)?->toISOString(),
            'ingested_at' => now()->toISOString(),
        ];
        $provenanceMetadata['event_sources'] = array_values(array_unique([
            ...($provenanceMetadata['event_sources'] ?? []),
            (string) ($provenance['source_type'] ?? 'api'),
        ]));

        if ((bool) ($provenance['test_data'] ?? false)) {
            $provenanceMetadata['test_data'] = true;
        }

        $changes['metadata'] = $provenanceMetadata;

        $recipient->fill($changes);

        if ($recipient->isDirty()) {
            $recipient->save();
            $updated = $recipient->wasRecentlyCreated ? false : true;
        }

        if ($created) {
            $updated = false;
        }

        return [
            'recipient' => $recipient,
            'created' => $created,
            'updated' => $updated && ! $created,
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{valid: bool, errors: array<string, string>}
     */
    public function validatePayload(array $payload): array
    {
        $errors = [];

        if (! filled($payload['external_event_id'] ?? null)) {
            $errors['external_event_id'] = 'external_event_id is required for idempotent ingestion.';
        }

        $eventType = (string) ($payload['event_type'] ?? '');
        if (! in_array($eventType, array_keys(CustomerVisitEventType::options()), true)) {
            $errors['event_type'] = 'Unsupported event_type. Allowed: '.implode(', ', array_keys(CustomerVisitEventType::options())).'.';
        }

        $email = $this->normalizer->normalizeEmail($payload['email'] ?? null);
        if (filled($payload['email'] ?? null) && ($email === null || filter_var($email, FILTER_VALIDATE_EMAIL) === false)) {
            $errors['email'] = 'email must be a valid email address.';
        }

        $phone = $this->normalizer->normalizePhone($payload['phone'] ?? null);
        if (filled($payload['phone'] ?? null) && ($phone === null || ! $this->normalizer->isE164Phone($phone))) {
            $errors['phone'] = 'phone must be a valid E.164 number (e.g. +15551234567).';
        }

        $hasPermissionGrant = $this->granted($payload['email_permission_state'] ?? null)
            || $this->granted($payload['sms_permission_state'] ?? null);
        if ($hasPermissionGrant && ! filled($payload['permission_source'] ?? null)) {
            $errors['permission_source'] = 'permission_source is required when any permission is granted.';
        }

        $locationKeys = array_filter([
            $payload['location_id'] ?? null,
            $payload['external_location_key'] ?? null,
        ], fn (mixed $value): bool => filled($value));

        if ($locationKeys === []) {
            $errors['location'] = 'One of location_id or external_location_key is required.';
        }

        if (! $this->granted($payload['email_permission_state'] ?? null)
            && ! in_array($payload['email_permission_state'] ?? null, [
                CustomerPermissionState::NOT_PROVIDED,
                CustomerPermissionState::DENIED,
            ], true)) {
            $errors['email_permission_state'] = 'Invalid email_permission_state.';
        }

        if (! $this->granted($payload['sms_permission_state'] ?? null)
            && ! in_array($payload['sms_permission_state'] ?? null, [
                CustomerPermissionState::NOT_PROVIDED,
                CustomerPermissionState::DENIED,
            ], true)) {
            $errors['sms_permission_state'] = 'Invalid sms_permission_state.';
        }

        $metadata = is_array($payload['metadata'] ?? null) ? $payload['metadata'] : [];
        $sensitive = $this->rejectedSensitiveFields($metadata);
        if ($sensitive !== []) {
            $errors['metadata'] = 'Sensitive fields are not accepted: '.implode(', ', $sensitive).'.';
        }

        return [
            'valid' => $errors === [],
            'errors' => $errors,
        ];
    }

    public function idempotencyKey(CustomerDataConnection $connection, string $externalEventId): string
    {
        return implode('|', [
            $connection->source_type,
            (string) $connection->id,
            $externalEventId,
        ]);
    }

    public function resolveLocation(Tenant $tenant, CustomerDataConnection $connection, array $payload): ?Location
    {
        $locationId = $payload['location_id'] ?? null;
        if (filled($locationId)) {
            $location = Location::query()->where('id', (int) $locationId)->where('tenant_id', $tenant->id)->first();

            return $location?->status === LocationStatus::ACTIVE ? $location : null;
        }

        $externalKey = (string) ($payload['external_location_key'] ?? '');
        if ($externalKey === '') {
            return null;
        }

        $mappedId = $connection->externalLocationMap()[$externalKey] ?? null;
        if ($mappedId === null) {
            return null;
        }

        $location = Location::query()->where('id', $mappedId)->where('tenant_id', $tenant->id)->first();

        return $location?->status === LocationStatus::ACTIVE ? $location : null;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $base
     * @return array<string, mixed>
     */
    private function storeRejected(
        Tenant $tenant,
        CustomerDataConnection $connection,
        array $payload,
        string $status,
        array $errors,
        bool $testData,
        array $base,
    ): array {
        $externalEventId = filled($payload['external_event_id'] ?? null) ? (string) $payload['external_event_id'] : null;
        $idempotencyKey = $externalEventId === null
            ? 'invalid:'.hash('sha256', json_encode($payload) ?: '')
            : $this->idempotencyKey($connection, $externalEventId);

        $existing = CustomerVisitEvent::query()
            ->where('tenant_id', $tenant->id)
            ->where('idempotency_key', $idempotencyKey)
            ->first();

        if ($existing !== null) {
            $base['status'] = CustomerVisitEventStatus::DUPLICATE;
            $base['event_id'] = (int) $existing->id;

            return $base;
        }

        $event = CustomerVisitEvent::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => null,
            'connection_id' => $connection->id,
            'source_type' => $connection->source_type,
            'source_connection_id' => $payload['source_connection_id'] ?? $connection->id,
            'external_event_id' => $externalEventId,
            'idempotency_key' => $idempotencyKey,
            'event_type' => (string) ($payload['event_type'] ?? 'unknown'),
            'status' => $status,
            'error_reason' => implode(' ', array_values($errors)),
            'test_data' => $testData,
            'metadata' => $this->safeMetadata($payload['metadata'] ?? []),
            'ingested_at' => now(),
        ]);

        $base['status'] = $status;
        $base['event_id'] = (int) $event->id;
        $base['errors'] = $errors;

        return $base;
    }

    private function granted(mixed $state): bool
    {
        return $state === CustomerPermissionState::GRANTED;
    }

    private function denied(mixed $state): bool
    {
        return $state === CustomerPermissionState::DENIED;
    }

    private function parseDate(mixed $value): ?Carbon
    {
        if (! filled($value)) {
            return null;
        }

        try {
            return Carbon::parse($value);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $metadata
     * @return array<string, string>
     */
    private function rejectedSensitiveFields(array $metadata): array
    {
        $found = [];
        foreach (array_keys($metadata) as $key) {
            $needle = strtolower((string) $key);
            foreach (self::REJECTED_SENSITIVE_KEYS as $rejected) {
                if (str_contains($needle, $rejected)) {
                    $found[] = (string) $key;
                    break;
                }
            }
        }

        return array_values(array_unique($found));
    }

    /**
     * Keep only safe, bounded metadata (no raw request bodies, no PII
     * beyond what the event columns already carry).
     *
     * @param  array<string, mixed>  $metadata
     * @return array<string, mixed>
     */
    private function safeMetadata(array $metadata): array
    {
        $safe = [];
        foreach ($metadata as $key => $value) {
            $needle = strtolower((string) $key);
            $rejected = false;
            foreach (self::REJECTED_SENSITIVE_KEYS as $sensitive) {
                if (str_contains($needle, $sensitive)) {
                    $rejected = true;
                    break;
                }
            }

            if ($rejected || str_contains($needle, 'raw') || str_contains($needle, 'body') || str_contains($needle, 'payload')) {
                continue;
            }

            $safe[$key] = $value;
        }

        return $safe;
    }
}
