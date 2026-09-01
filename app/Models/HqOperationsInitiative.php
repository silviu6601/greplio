<?php

namespace App\Models;

use App\Constants\HqInitiativeStatus;
use Database\Factories\HqOperationsInitiativeFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class HqOperationsInitiative extends Model
{
    /** @use HasFactory<HqOperationsInitiativeFactory> */
    use HasFactory;

    protected $fillable = [
        'tenant_id',
        'issue_type',
        'title',
        'status',
        'owner_user_id',
        'due_at',
        'affected_location_ids',
        'source_issue_ids',
        'created_by_user_id',
        'completed_at',
        'completed_by_user_id',
    ];

    protected $attributes = [
        'status' => HqInitiativeStatus::ACTIVE,
    ];

    protected function casts(): array
    {
        return [
            'due_at' => 'datetime',
            'completed_at' => 'datetime',
            'affected_location_ids' => 'array',
            'source_issue_ids' => 'array',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_user_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function completedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'completed_by_user_id');
    }
}
