<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Step 24H.4.1 — a report schedule recipient (workspace member or external
 * report-only email address). Never a user account or a contact record.
 */
class ReportScheduleRecipient extends Model
{
    public const TYPE_USER = 'user';

    public const TYPE_EMAIL = 'email';

    protected $fillable = [
        'report_schedule_id',
        'recipient_type',
        'user_id',
        'email',
        'recipient_key',
    ];

    public function schedule(): BelongsTo
    {
        return $this->belongsTo(ReportSchedule::class, 'report_schedule_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
