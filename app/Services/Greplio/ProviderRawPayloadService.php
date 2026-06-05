<?php

namespace App\Services\Greplio;

use App\Models\Location;
use App\Models\ProviderRawPayload;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use JsonException;

class ProviderRawPayloadService
{
    public function __construct(
        private DataForSeoRawPayloadSanitizer $sanitizer,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public function store(
        Tenant|int $tenant,
        Location|int|null $location,
        string $providerSlug,
        string $payloadType,
        array $payload,
        ?Model $source = null,
        ?string $externalTaskId = null,
        ?string $externalObjectId = null,
    ): ?ProviderRawPayload {
        $sanitizedPayload = $this->sanitizer->sanitize($payload);
        $payloadHash = $this->hash($sanitizedPayload);

        if (! config('services.greplio.store_provider_raw_payloads', true)) {
            return null;
        }

        $tenantId = $tenant instanceof Tenant ? $tenant->id : $tenant;
        $locationId = $location instanceof Location ? $location->id : $location;
        $receivedAt = Carbon::now();
        $retentionDays = (int) config('services.greplio.provider_raw_payload_retention_days', 180);

        return ProviderRawPayload::query()->updateOrCreate([
            'tenant_id' => $tenantId,
            'provider_slug' => $providerSlug,
            'payload_type' => $payloadType,
            'source_type' => $source === null ? null : class_basename($source),
            'source_id' => $source?->getKey(),
            'external_task_id' => $externalTaskId,
            'external_object_id' => $externalObjectId,
            'payload_hash' => $payloadHash,
        ], [
            'location_id' => $locationId,
            'payload_json' => $sanitizedPayload,
            'payload_schema_version' => 1,
            'received_at' => $receivedAt,
            'expires_at' => $retentionDays > 0 ? $receivedAt->copy()->addDays($retentionDays) : null,
        ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function sanitizedHash(array $payload): string
    {
        return $this->hash($this->sanitizer->sanitize($payload));
    }

    /**
     * @param  array<mixed>  $payload
     */
    private function hash(array $payload): string
    {
        $normalizedPayload = $this->sortKeysRecursively($payload);

        try {
            return hash('sha256', json_encode($normalizedPayload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        } catch (JsonException) {
            return hash('sha256', serialize($normalizedPayload));
        }
    }

    /**
     * @param  array<mixed>  $payload
     * @return array<mixed>
     */
    private function sortKeysRecursively(array $payload): array
    {
        foreach ($payload as $key => $value) {
            if (is_array($value)) {
                $payload[$key] = $this->sortKeysRecursively($value);
            }
        }

        if (! array_is_list($payload)) {
            ksort($payload);
        }

        return $payload;
    }
}
