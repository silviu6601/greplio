<?php

namespace App\Models;

use Database\Factories\BusinessIssueFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Durable business issue from recurring review evidence (Step 6A).
 *
 * One durable row per (tenant, location, issue_key). Lifecycle:
 * open -> action_prepared -> action_in_progress -> monitoring -> improving /
 * resolved / dismissed. Outcome fields store like-for-like baseline/current
 * counts only; no raw review text and no causal claims are stored.
 */
class BusinessIssue extends Model
{
    /** @use HasFactory<BusinessIssueFactory> */
    use HasFactory;

    public const STATUS_OPEN = 'open';

    public const STATUS_ACTION_PREPARED = 'action_prepared';

    public const STATUS_ACTION_IN_PROGRESS = 'action_in_progress';

    public const STATUS_MONITORING = 'monitoring';

    public const STATUS_IMPROVING = 'improving';

    public const STATUS_RESOLVED = 'resolved';

    public const STATUS_DISMISSED = 'dismissed';

    public const ACTION_NOT_STARTED = 'not_started';

    public const ACTION_COMPLETED = 'completed';

    public const OUTCOME_AWAITING_DATA = 'awaiting_outcome_data';

    public const OUTCOME_NOT_STARTED = 'action_not_started';

    public const OUTCOME_NO_CHANGE = 'no_measurable_change';

    public const OUTCOME_IMPROVING = 'signal_improving';

    public const OUTCOME_WORSENING = 'signal_worsening';

    public const OUTCOME_NOT_RECURRING = 'signal_not_recurring';

    public const OUTCOME_INSUFFICIENT_DATA = 'insufficient_data';

    protected $fillable = [
        'tenant_id',
        'location_id',
        'issue_type',
        'issue_key',
        'title',
        'summary',
        'source_type',
        'source_fingerprint',
        'severity',
        'status',
        'evidence_count',
        'current_period_count',
        'previous_period_count',
        'first_observed_at',
        'last_observed_at',
        'resolved_at',
        'action_status',
        'action_resource_type',
        'action_resource_id',
        'action_prepared_at',
        'outcome_state',
        'outcome_metric',
        'baseline_value',
        'current_value',
        'outcome_observed_at',
        'metadata',
        'evidence_sources',
    ];

    protected $attributes = [
        'severity' => 'medium',
        'status' => self::STATUS_OPEN,
        'action_status' => self::ACTION_NOT_STARTED,
        'outcome_state' => self::OUTCOME_AWAITING_DATA,
    ];

    protected function casts(): array
    {
        return [
            'evidence_count' => 'integer',
            'current_period_count' => 'integer',
            'previous_period_count' => 'integer',
            'first_observed_at' => 'datetime',
            'last_observed_at' => 'datetime',
            'resolved_at' => 'datetime',
            'action_prepared_at' => 'datetime',
            'baseline_value' => 'integer',
            'current_value' => 'integer',
            'outcome_observed_at' => 'datetime',
            'metadata' => 'array',
            'evidence_sources' => 'array',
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
}
