<?php

namespace App\Models;

use Database\Factories\ManagementTemplateApplicationFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ManagementTemplateApplication extends Model
{
    /** @use HasFactory<ManagementTemplateApplicationFactory> */
    use HasFactory;

    protected $fillable = [
        'template_id',
        'agency_id',
        'tenant_id',
        'scope_key',
        'location_id',
        'status',
        'settings_snapshot',
        'external_autonomy_confirmed',
        'created_by_user_id',
    ];

    protected $attributes = [
        'scope_key' => 'tenant',
        'status' => 'applied',
        'external_autonomy_confirmed' => false,
    ];

    protected function casts(): array
    {
        return [
            'settings_snapshot' => 'array',
            'external_autonomy_confirmed' => 'boolean',
        ];
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(ManagementTemplate::class, 'template_id');
    }

    public function agency(): BelongsTo
    {
        return $this->belongsTo(AgencyAccount::class, 'agency_id');
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }
}
