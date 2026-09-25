<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ReviewReminderOccurrence extends Model
{
    protected $fillable = [
        'tenant_id',
        'location_id',
        'review_reminder_id',
        'user_id',
        'scheduled_for',
        'occurrence_key',
        'dispatched_at',
        'acknowledged_at',
        'snoozed_until',
        'skipped_reason',
        'channel_summary',
        'notification_dedupe_key',
    ];

    protected function casts(): array
    {
        return [
            'scheduled_for' => 'datetime',
            'dispatched_at' => 'datetime',
            'acknowledged_at' => 'datetime',
            'snoozed_until' => 'datetime',
            'channel_summary' => 'array',
        ];
    }

    public function reminder(): BelongsTo
    {
        return $this->belongsTo(ReviewReminder::class, 'review_reminder_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }
}
