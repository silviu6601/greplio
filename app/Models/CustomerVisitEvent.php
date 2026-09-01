<?php

namespace App\Models;

use App\Constants\CustomerVisitEventStatus;
use Database\Factories\CustomerVisitEventFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CustomerVisitEvent extends Model
{
    /** @use HasFactory<CustomerVisitEventFactory> */
    use HasFactory;

    protected $fillable = [
        'tenant_id',
        'location_id',
        'connection_id',
        'source_type',
        'source_connection_id',
        'external_event_id',
        'idempotency_key',
        'event_type',
        'customer_external_id',
        'first_name',
        'last_name',
        'email',
        'phone_normalized',
        'occurred_at',
        'language',
        'email_permission_state',
        'sms_permission_state',
        'permission_source',
        'permission_captured_at',
        'status',
        'error_reason',
        'test_data',
        'recipient_id',
        'metadata',
        'ingested_at',
    ];

    protected $attributes = [
        'status' => CustomerVisitEventStatus::ACCEPTED,
        'email_permission_state' => 'not_provided',
        'sms_permission_state' => 'not_provided',
        'test_data' => false,
    ];

    protected function casts(): array
    {
        return [
            'occurred_at' => 'datetime',
            'permission_captured_at' => 'datetime',
            'ingested_at' => 'datetime',
            'test_data' => 'boolean',
            'metadata' => 'array',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    public function connection(): BelongsTo
    {
        return $this->belongsTo(CustomerDataConnection::class, 'connection_id');
    }

    public function recipient(): BelongsTo
    {
        return $this->belongsTo(ReviewRequestRecipient::class, 'recipient_id');
    }
}
