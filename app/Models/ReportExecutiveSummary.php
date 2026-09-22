<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Step 33A — shadow-only executive report intelligence for one (period, scope).
 * Never read by the production Reports page, delivery or scheduling.
 */
class ReportExecutiveSummary extends Model
{
    public const STATUS_OK = 'ok';

    public const STATUS_REUSED = 'reused';

    public const STATUS_DETERMINISTIC = 'deterministic';

    public const STATUS_FAILED = 'failed';

    protected $fillable = [
        'tenant_id',
        'period_key',
        'period_type',
        'period_start',
        'period_end',
        'scope_key',
        'location_ids',
        'prompt_version',
        'playbook_version',
        'truth_fingerprint',
        'status',
        'summary',
        'payload',
        'provider',
        'model',
        'input_tokens',
        'output_tokens',
        'reasoning_tokens',
        'latency_ms',
        'request_id',
        'failure_reason',
        'generated_at',
    ];

    protected function casts(): array
    {
        return [
            'location_ids' => 'array',
            'payload' => 'array',
            'period_start' => 'date',
            'period_end' => 'date',
            'input_tokens' => 'integer',
            'output_tokens' => 'integer',
            'reasoning_tokens' => 'integer',
            'latency_ms' => 'float',
            'generated_at' => 'datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }
}
