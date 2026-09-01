<?php

namespace App\Models;

use App\Constants\GreplioAutonomyMode;
use Database\Factories\GreplioAutonomyPolicyFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GreplioAutonomyPolicy extends Model
{
    /** @use HasFactory<GreplioAutonomyPolicyFactory> */
    use HasFactory;

    protected $fillable = [
        'tenant_id',
        'location_id',
        'action_type',
        'mode',
        'enabled',
        'limits',
        'created_by_user_id',
        'updated_by_user_id',
    ];

    protected $attributes = [
        'mode' => GreplioAutonomyMode::APPROVAL_REQUIRED,
        'enabled' => true,
    ];

    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'limits' => 'array',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by_user_id');
    }

    public function isTenantScope(): bool
    {
        return $this->location_id === null;
    }
}
