<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ReviewGrowthReminder extends Model
{
    protected $fillable = [
        'tenant_id',
        'location_id',
        'material_id',
        'title',
        'status',
        'due_at',
        'snooze_until',
        'completed_at',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'due_at' => 'datetime',
            'snooze_until' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    public function material(): BelongsTo
    {
        return $this->belongsTo(ReviewGrowthMaterial::class, 'material_id');
    }
}
