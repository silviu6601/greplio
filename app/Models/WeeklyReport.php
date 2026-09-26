<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WeeklyReport extends Model
{
    protected $fillable = [
        'tenant_id',
        'period_type',
        'period_start',
        'period_end',
        'location_scope',
        'location_ids',
        'location_scope_key',
        'summary_text',
        'metrics',
        'recommended_actions',
        'generated_at',
        'material_fingerprint',
        'facts',
        'lifecycle_window',
        'status',
        'ai_used',
        'ai_model',
    ];

    protected function casts(): array
    {
        return [
            'location_ids' => 'array',
            'period_start' => 'date',
            'period_end' => 'date',
            'metrics' => 'array',
            'recommended_actions' => 'array',
            'facts' => 'array',
            'generated_at' => 'datetime',
            'ai_used' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<Tenant, $this>
     */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }
}
