<?php

namespace App\Models;

use App\Constants\ReputationTaskStatus;
use App\Constants\ReputationTaskType;
use Database\Factories\ReputationTaskFactory;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ReputationTask extends Model
{
    /** @use HasFactory<ReputationTaskFactory> */
    use HasFactory;

    protected $fillable = [
        'tenant_id',
        'location_id',
        'task_type',
        'status',
        'title',
        'description',
        'due_at',
        'completed_at',
        'completed_by_user_id',
        'reopened_by_user_id',
        'reopened_at',
        'assigned_to_user_id',
        'proof_upload_path',
        'completion_note',
        'reopen_note',
        'recurrence',
        'source',
        'source_key',
        'metadata',
    ];

    protected $attributes = [
        'task_type' => ReputationTaskType::REPLY_TO_REVIEWS,
        'status' => ReputationTaskStatus::OPEN,
    ];

    protected function casts(): array
    {
        return [
            'due_at' => 'datetime',
            'completed_at' => 'datetime',
            'reopened_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (ReputationTask $reputationTask) {
            if ($reputationTask->location_id !== null) {
                $location = Location::query()->find($reputationTask->location_id);

                if ($location !== null) {
                    $reputationTask->tenant_id = $location->tenant_id;
                }
            }
        });
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    public function assignedToUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to_user_id');
    }

    public function completedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'completed_by_user_id');
    }

    public function reopenedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reopened_by_user_id');
    }

    protected function isOverdue(): Attribute
    {
        return Attribute::get(fn (): bool => $this->completed_at === null
            && $this->due_at !== null
            && $this->due_at->isPast()
            && $this->status !== ReputationTaskStatus::COMPLETED);
    }
}
