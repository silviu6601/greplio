<?php

namespace App\Models;

use App\Services\Greplio\ProfileManager\ProfileBusinessInformationPreparer;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Step 35B — a prepared (never published) Profile Health suggestion.
 *
 * Only current wording may be shown: the context fingerprint must still match
 * the latest verified profile facts.
 */
class GoogleProfileHealthPreparation extends Model
{
    public const TYPE_BUSINESS_INFORMATION = 'business_information';

    protected $fillable = [
        'tenant_id',
        'location_id',
        'artifact_type',
        'payload',
        'source_facts',
        'context_fingerprint',
        'prompt_version',
        'provider',
        'model',
        'generated_at',
    ];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'source_facts' => 'array',
            'generated_at' => 'datetime',
        ];
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    /**
     * A preparation is only trustworthy while its grounding facts are current.
     */
    public function isCurrent(
        string $fingerprint,
        string $promptVersion = ProfileBusinessInformationPreparer::PROMPT_VERSION,
    ): bool {
        return $fingerprint !== ''
            && (string) $this->context_fingerprint === $fingerprint
            && (string) $this->prompt_version === $promptVersion;
    }

    /**
     * @return array<int, string>
     */
    public function services(): array
    {
        return array_values(array_filter(array_map('strval', (array) data_get($this->payload, 'services', [])), fn (string $value): bool => trim($value) !== ''));
    }

    /**
     * @return array<int, string>
     */
    public function attributes(): array
    {
        return array_values(array_filter(array_map('strval', (array) data_get($this->payload, 'attributes', [])), fn (string $value): bool => trim($value) !== ''));
    }

    public function description(): string
    {
        return trim((string) data_get($this->payload, 'description', ''));
    }
}
