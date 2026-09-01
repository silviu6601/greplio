<?php

namespace App\Models;

use App\Constants\AgencyClientPriority;
use Database\Factories\AgencyClientSummaryFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AgencyClientSummary extends Model
{
    /** @use HasFactory<AgencyClientSummaryFactory> */
    use HasFactory;

    protected $fillable = [
        'agency_id',
        'tenant_id',
        'priority',
        'priority_rank',
        'summary',
        'generated_at',
    ];

    protected $attributes = [
        'priority' => AgencyClientPriority::MANAGEMENT_ACTIVE,
        'priority_rank' => 99,
    ];

    protected function casts(): array
    {
        return [
            'priority_rank' => 'integer',
            'summary' => 'array',
            'generated_at' => 'datetime',
        ];
    }

    public function agency(): BelongsTo
    {
        return $this->belongsTo(AgencyAccount::class, 'agency_id');
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }
}
