<?php

namespace App\Models;

use Database\Factories\ManagementTemplateFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ManagementTemplate extends Model
{
    /** @use HasFactory<ManagementTemplateFactory> */
    use HasFactory;

    protected $fillable = [
        'uuid',
        'scope',
        'agency_id',
        'tenant_id',
        'name',
        'template_type',
        'version',
        'settings',
        'is_active',
        'created_by_user_id',
    ];

    protected $attributes = [
        'scope' => 'agency',
        'version' => 1,
        'is_active' => true,
    ];

    protected function casts(): array
    {
        return [
            'settings' => 'array',
            'version' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    public function agency(): BelongsTo
    {
        return $this->belongsTo(AgencyAccount::class, 'agency_id');
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function applications(): HasMany
    {
        return $this->hasMany(ManagementTemplateApplication::class, 'template_id');
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }
}
