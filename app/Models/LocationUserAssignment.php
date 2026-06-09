<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use InvalidArgumentException;

class LocationUserAssignment extends Model
{
    use HasFactory;

    public const ROLE_REGIONAL_MANAGER = 'regional_manager';

    public const ROLE_LOCATION_MANAGER = 'location_manager';

    public const ROLE_STAFF = 'staff';

    public const ROLE_COMPLIANCE_REVIEWER = 'compliance_reviewer';

    public const ROLE_READ_ONLY = 'read_only';

    public const ASSIGNMENT_ROLES = [
        self::ROLE_REGIONAL_MANAGER,
        self::ROLE_LOCATION_MANAGER,
        self::ROLE_STAFF,
        self::ROLE_COMPLIANCE_REVIEWER,
        self::ROLE_READ_ONLY,
    ];

    protected $fillable = [
        'tenant_id',
        'location_id',
        'user_id',
        'assignment_role',
        'receives_alerts',
        'receives_tasks',
        'receives_reports',
        'is_primary',
        'created_by_user_id',
    ];

    protected $attributes = [
        'receives_alerts' => true,
        'receives_tasks' => true,
        'receives_reports' => false,
        'is_primary' => false,
    ];

    protected function casts(): array
    {
        return [
            'receives_alerts' => 'boolean',
            'receives_tasks' => 'boolean',
            'receives_reports' => 'boolean',
            'is_primary' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (LocationUserAssignment $assignment): void {
            $assignment->validateTenantScope();
        });
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function createdByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    private function validateTenantScope(): void
    {
        if ($this->assignment_role !== null && ! in_array($this->assignment_role, self::ASSIGNMENT_ROLES, true)) {
            throw new InvalidArgumentException(__('Invalid location assignment role.'));
        }

        $locationBelongsToTenant = Location::query()
            ->whereKey($this->location_id)
            ->where('tenant_id', $this->tenant_id)
            ->exists();

        if (! $locationBelongsToTenant) {
            throw new InvalidArgumentException(__('The selected location does not belong to this tenant.'));
        }

        $userBelongsToTenant = User::query()
            ->whereKey($this->user_id)
            ->whereHas('tenants', fn ($query) => $query->whereKey($this->tenant_id))
            ->exists();

        if (! $userBelongsToTenant) {
            throw new InvalidArgumentException(__('The selected user is not a member of this tenant.'));
        }
    }
}
