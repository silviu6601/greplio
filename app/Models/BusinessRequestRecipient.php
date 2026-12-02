<?php

namespace App\Models;

use Database\Factories\BusinessRequestRecipientFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BusinessRequestRecipient extends Model
{
    /** @use HasFactory<BusinessRequestRecipientFactory> */
    use HasFactory;

    protected $fillable = [
        'uuid',
        'business_request_id',
        'user_id',
        'delivery_status',
        'email_status',
        'email_sent_at',
        'email_failure',
        'reminder_count',
        'last_reminded_at',
        'delivered_at',
        'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'delivered_at' => 'datetime',
            'completed_at' => 'datetime',
            'email_sent_at' => 'datetime',
            'last_reminded_at' => 'datetime',
            'reminder_count' => 'integer',
        ];
    }

    public function request(): BelongsTo
    {
        return $this->belongsTo(BusinessRequest::class, 'business_request_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
