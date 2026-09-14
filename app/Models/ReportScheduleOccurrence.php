<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Step 24H.4.1 — occurrence ledger.
 *
 * The unique (report_schedule_id, occurrence_key) index is the database-level
 * guarantee that one scheduled occurrence can never execute twice, even when
 * two workers race or the command runs twice.
 */
class ReportScheduleOccurrence extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_GENERATED = 'generated';

    public const STATUS_DELIVERED = 'delivered';

    public const STATUS_PARTIAL = 'partial';

    public const STATUS_FAILED = 'failed';

    public const STATUS_SKIPPED = 'skipped';

    protected $fillable = [
        'report_schedule_id',
        'tenant_id',
        'occurrence_key',
        'status',
        'weekly_report_id',
        'delivered_recipients',
        'error_message',
        'attempted_at',
        'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'delivered_recipients' => 'array',
            'attempted_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    public function schedule(): BelongsTo
    {
        return $this->belongsTo(ReportSchedule::class, 'report_schedule_id');
    }

    public function report(): BelongsTo
    {
        return $this->belongsTo(WeeklyReport::class, 'weekly_report_id');
    }
}
