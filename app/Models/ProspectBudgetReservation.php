<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProspectBudgetReservation extends Model
{
    protected $fillable = [
        'reference_hash',
        'usage_date',
        'reserved_usd',
        'actual_usd',
        'category',
        'status',
        'settled_at',
    ];

    protected function casts(): array
    {
        return [
            'usage_date' => 'date',
            'reserved_usd' => 'decimal:6',
            'actual_usd' => 'decimal:6',
            'settled_at' => 'datetime',
        ];
    }
}
