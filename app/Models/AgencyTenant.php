<?php

namespace App\Models;

use App\Constants\AgencyRelationshipType;
use App\Constants\AgencyTenantStatus;
use Database\Factories\AgencyTenantFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AgencyTenant extends Model
{
    /** @use HasFactory<AgencyTenantFactory> */
    use HasFactory;

    protected $fillable = [
        'agency_id',
        'tenant_id',
        'status',
        'relationship_type',
        'display_name_override',
        'managed_since',
        'created_by_user_id',
        'metadata',
    ];

    protected $attributes = [
        'status' => AgencyTenantStatus::ACCEPTED,
        'relationship_type' => AgencyRelationshipType::MANAGED_CLIENT,
    ];

    protected function casts(): array
    {
        return [
            'managed_since' => 'datetime',
            'metadata' => 'array',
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

    public function createdByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }
}
