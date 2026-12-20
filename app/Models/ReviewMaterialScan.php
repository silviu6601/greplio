<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ReviewMaterialScan extends Model
{
    protected $fillable = [
        'material_id',
        'tenant_id',
        'location_id',
        'visitor_key',
        'user_agent',
        'scanned_at',
    ];

    protected function casts(): array
    {
        return [
            'scanned_at' => 'datetime',
        ];
    }

    public function material(): BelongsTo
    {
        return $this->belongsTo(ReviewGrowthMaterial::class, 'material_id');
    }
}
