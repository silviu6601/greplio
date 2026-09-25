<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ReviewTrainingCompletion extends Model
{
    protected $fillable = [
        'tenant_id',
        'location_id',
        'review_training_id',
        'user_id',
        'viewed_at',
        'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'viewed_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    public function training(): BelongsTo
    {
        return $this->belongsTo(ReviewTraining::class, 'review_training_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
