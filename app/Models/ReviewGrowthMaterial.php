<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ReviewGrowthMaterial extends Model
{
    protected $fillable = [
        'uuid',
        'tenant_id',
        'location_id',
        'material_type',
        'title',
        'review_url',
        'scan_url',
        'qr_path',
        'png_path',
        'pdf_path',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'uuid' => 'string',
        ];
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    public function scans(): HasMany
    {
        return $this->hasMany(ReviewMaterialScan::class, 'material_id');
    }
}
