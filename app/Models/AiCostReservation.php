<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AiCostReservation extends Model
{
    protected $fillable = [
        'uuid',
        'ai_brain_feature_id',
        'operation',
        'provider',
        'model',
        'status',
        'pricing_status',
        'reserved_cost_usd',
        'estimated_cost_usd',
        'provider_confirmed_cost_usd',
        'cost_basis',
        'input_tokens',
        'output_tokens',
        'error_category',
        'error_message',
        'expires_at',
        'settled_at',
    ];

    protected function casts(): array
    {
        return [
            'reserved_cost_usd' => 'decimal:6',
            'estimated_cost_usd' => 'decimal:6',
            'provider_confirmed_cost_usd' => 'decimal:6',
            'input_tokens' => 'integer',
            'output_tokens' => 'integer',
            'expires_at' => 'datetime',
            'settled_at' => 'datetime',
        ];
    }

    public function feature(): BelongsTo
    {
        return $this->belongsTo(AiBrainFeature::class, 'ai_brain_feature_id');
    }
}
