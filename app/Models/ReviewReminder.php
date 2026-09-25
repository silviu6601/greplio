<?php

namespace App\Models;

use Database\Factories\ReviewReminderFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ReviewReminder extends Model
{
    /** @use HasFactory<ReviewReminderFactory> */
    use HasFactory;

    public const DEFAULT_WEEKDAYS = [1, 2, 3, 4, 5];

    protected $fillable = [
        'tenant_id',
        'location_id',
        'recipient_user_ids',
        'weekdays',
        'remind_at',
        'timezone',
        'use_working_hours',
        'enabled',
        'created_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'recipient_user_ids' => 'array',
            'weekdays' => 'array',
            'use_working_hours' => 'boolean',
            'enabled' => 'boolean',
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

    public function occurrences(): HasMany
    {
        return $this->hasMany(ReviewReminderOccurrence::class);
    }
}
