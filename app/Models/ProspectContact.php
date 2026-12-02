<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProspectContact extends Model
{
    protected $fillable = [
        'prospect_report_id',
        'email',
        'contact_consent',
        'marketing_consent',
        'suppressed',
        'suppressed_at',
    ];

    protected function casts(): array
    {
        return [
            'contact_consent' => 'boolean',
            'marketing_consent' => 'boolean',
            'suppressed' => 'boolean',
            'suppressed_at' => 'datetime',
        ];
    }

    public function report(): BelongsTo
    {
        return $this->belongsTo(ProspectReport::class, 'prospect_report_id');
    }
}
