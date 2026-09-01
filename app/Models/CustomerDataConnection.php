<?php

namespace App\Models;

use App\Constants\CustomerDataConnectionStatus;
use Database\Factories\CustomerDataConnectionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CustomerDataConnection extends Model
{
    /** @use HasFactory<CustomerDataConnectionFactory> */
    use HasFactory;

    protected $fillable = [
        'tenant_id',
        'name',
        'source_type',
        'external_location_mapping',
        'token_hash',
        'token_preview',
        'status',
        'last_used_at',
        'last_ingestion_at',
        'events_received',
        'events_accepted',
        'events_duplicate',
        'events_invalid',
        'events_unresolved',
        'recipients_created',
        'recipients_updated',
        'last_errors',
        'created_by_user_id',
    ];

    protected $attributes = [
        'status' => CustomerDataConnectionStatus::ACTIVE,
        'events_received' => 0,
        'events_accepted' => 0,
        'events_duplicate' => 0,
        'events_invalid' => 0,
        'events_unresolved' => 0,
        'recipients_created' => 0,
        'recipients_updated' => 0,
        'last_errors' => 0,
    ];

    protected function casts(): array
    {
        return [
            'external_location_mapping' => 'array',
            'last_used_at' => 'datetime',
            'last_ingestion_at' => 'datetime',
            'events_received' => 'integer',
            'events_accepted' => 'integer',
            'events_duplicate' => 'integer',
            'events_invalid' => 'integer',
            'events_unresolved' => 'integer',
            'recipients_created' => 'integer',
            'recipients_updated' => 'integer',
            'last_errors' => 'integer',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(CustomerVisitEvent::class, 'connection_id');
    }

    public function isActive(): bool
    {
        return $this->status === CustomerDataConnectionStatus::ACTIVE;
    }

    /**
     * External location key => Greplio location id mapping.
     *
     * @return array<string, int>
     */
    public function externalLocationMap(): array
    {
        $map = $this->external_location_mapping ?? [];

        $normalized = [];
        foreach ($map as $key => $value) {
            if (is_array($value)) {
                $externalKey = filled($value['external_key'] ?? null) ? (string) $value['external_key'] : (string) $key;
                $locationId = (int) ($value['location_id'] ?? 0);
            } else {
                $externalKey = (string) $key;
                $locationId = (int) $value;
            }
            if ($locationId > 0) {
                $normalized[$externalKey] = $locationId;
            }
        }

        return $normalized;
    }

    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    public static function generateToken(): string
    {
        return bin2hex(random_bytes(32));
    }

    public static function tokenPreview(string $token): string
    {
        return '…'.substr($token, -6);
    }

    public function touchLastUsed(): void
    {
        $this->forceFill(['last_used_at' => now()])->saveQuietly();
    }

    /**
     * @param  array<string, mixed>  $summary
     */
    public function recordIngestion(array $summary): void
    {
        $this->forceFill([
            'last_ingestion_at' => now(),
            'events_received' => $this->events_received + (int) ($summary['total'] ?? 0),
            'events_accepted' => $this->events_accepted + (int) ($summary['accepted'] ?? 0),
            'events_duplicate' => $this->events_duplicate + (int) ($summary['duplicate'] ?? 0),
            'events_invalid' => $this->events_invalid + (int) ($summary['invalid'] ?? 0),
            'events_unresolved' => $this->events_unresolved + (int) ($summary['unresolved_location'] ?? 0),
            'recipients_created' => $this->recipients_created + (int) ($summary['recipients_created'] ?? 0),
            'recipients_updated' => $this->recipients_updated + (int) ($summary['recipients_updated'] ?? 0),
            'last_errors' => (int) ($summary['invalid'] ?? 0) + (int) ($summary['unresolved_location'] ?? 0),
        ])->saveQuietly();
    }
}
