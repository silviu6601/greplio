<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProspectRightsReview extends Model
{
    protected $fillable = [
        'reviewed_by',
        'environment',
        'reviewed_at',
        'reviewed_sources',
        'covered_uses',
        'exclusions',
        'retention_notes',
        'unresolved_questions',
        'decision',
    ];

    protected function casts(): array
    {
        return [
            'reviewed_at' => 'datetime',
            'reviewed_sources' => 'array',
            'covered_uses' => 'array',
            'exclusions' => 'array',
        ];
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}
