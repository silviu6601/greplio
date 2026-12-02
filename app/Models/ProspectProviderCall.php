<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProspectProviderCall extends Model
{
    protected $fillable = [
        'prospect_search_id',
        'prospect_report_id',
        'operation',
        'idempotency_key',
        'status',
        'attempt',
        'result',
        'cost_usd',
        'cost_basis',
        'error_code',
        'error_message',
        'started_at',
        'finished_at',
    ];

    protected function casts(): array
    {
        return [
            'result' => 'array',
            'cost_usd' => 'decimal:6',
            'attempt' => 'integer',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }
}
