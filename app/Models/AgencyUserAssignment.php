<?php

namespace App\Models;

use App\Constants\AgencyRole;
use Database\Factories\AgencyUserAssignmentFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class AgencyUserAssignment extends Model
{
    /** @use HasFactory<AgencyUserAssignmentFactory> */
    use HasFactory;

    protected $fillable = [
        'agency_id',
        'user_id',
        'role',
        'all_clients',
    ];

    protected $attributes = [
        'role' => AgencyRole::AGENCY_MANAGER,
        'all_clients' => true,
    ];

    protected function casts(): array
    {
        return [
            'all_clients' => 'boolean',
        ];
    }

    public function agency(): BelongsTo
    {
        return $this->belongsTo(AgencyAccount::class, 'agency_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function tenantScopes(): BelongsToMany
    {
        return $this->belongsToMany(Tenant::class, 'agency_user_tenant_scopes', 'user_id', 'tenant_id')
            ->wherePivot('agency_id', $this->agency_id)
            ->withPivot('agency_id');
    }
}
