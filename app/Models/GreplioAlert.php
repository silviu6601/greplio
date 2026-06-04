<?php

namespace App\Models;

use App\Constants\GreplioAlertSeverity;
use App\Constants\GreplioAlertStatus;
use Database\Factories\GreplioAlertFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GreplioAlert extends Model
{
    /** @use HasFactory<GreplioAlertFactory> */
    use HasFactory;

    protected $fillable = [
        'tenant_id',
        'location_id',
        'review_id',
        'review_risk_alert_id',
        'review_reply_draft_id',
        'review_sync_run_id',
        'business_profile_sync_run_id',
        'business_profile_snapshot_id',
        'reputation_task_id',
        'alert_type',
        'status',
        'severity',
        'alert_key',
        'custom_key',
        'title',
        'message',
        'metadata',
        'acknowledged_at',
        'resolved_at',
        'dismissed_at',
    ];

    protected $attributes = [
        'status' => GreplioAlertStatus::PENDING,
        'severity' => GreplioAlertSeverity::INFO,
    ];

    protected function casts(): array
    {
        return [
            'metadata' => 'array',
            'acknowledged_at' => 'datetime',
            'resolved_at' => 'datetime',
            'dismissed_at' => 'datetime',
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

    public function review(): BelongsTo
    {
        return $this->belongsTo(Review::class);
    }

    public function reviewRiskAlert(): BelongsTo
    {
        return $this->belongsTo(ReviewRiskAlert::class);
    }

    public function reviewReplyDraft(): BelongsTo
    {
        return $this->belongsTo(ReviewReplyDraft::class);
    }

    public function reviewSyncRun(): BelongsTo
    {
        return $this->belongsTo(ReviewSyncRun::class);
    }

    public function businessProfileSyncRun(): BelongsTo
    {
        return $this->belongsTo(BusinessProfileSyncRun::class);
    }

    public function businessProfileSnapshot(): BelongsTo
    {
        return $this->belongsTo(BusinessProfileSnapshot::class);
    }

    public function reputationTask(): BelongsTo
    {
        return $this->belongsTo(ReputationTask::class);
    }
}
