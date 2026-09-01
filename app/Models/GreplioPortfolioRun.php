<?php

namespace App\Models;

use Database\Factories\GreplioPortfolioRunFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GreplioPortfolioRun extends Model
{
    /** @use HasFactory<GreplioPortfolioRunFactory> */
    use HasFactory;

    protected $fillable = [
        'tenant_id',
        'trigger_type',
        'started_at',
        'completed_at',
        'status',
        'locations_considered',
        'actions_prepared',
        'actions_auto_executed',
        'actions_waiting_human',
        'blocked_actions',
        'failures',
        'metadata',
    ];

    protected $attributes = [
        'trigger_type' => 'scheduled',
        'status' => 'running',
        'locations_considered' => 0,
        'actions_prepared' => 0,
        'actions_auto_executed' => 0,
        'actions_waiting_human' => 0,
        'blocked_actions' => 0,
        'failures' => 0,
    ];

    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
            'locations_considered' => 'integer',
            'actions_prepared' => 'integer',
            'actions_auto_executed' => 'integer',
            'actions_waiting_human' => 'integer',
            'blocked_actions' => 'integer',
            'failures' => 'integer',
            'metadata' => 'array',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }
}
