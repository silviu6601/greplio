<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProspectOutreachDraft extends Model
{
    protected $fillable = [
        'prospect_report_id',
        'created_by',
        'body',
        'evidence_keys',
        'status',
    ];

    protected function casts(): array
    {
        return ['evidence_keys' => 'array'];
    }

    public function report(): BelongsTo
    {
        return $this->belongsTo(ProspectReport::class, 'prospect_report_id');
    }
}
