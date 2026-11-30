<?php

namespace App\Models;

use App\Constants\LocationOnboardingStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LocationOnboarding extends Model
{
    protected $fillable = [
        'tenant_id',
        'user_id',
        'bundle_team_id',
        'google_account_id',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'status' => LocationOnboardingStatus::class,
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function statusEnum(): LocationOnboardingStatus
    {
        return $this->status instanceof LocationOnboardingStatus
            ? $this->status
            : LocationOnboardingStatus::tryFrom((string) $this->status) ?? LocationOnboardingStatus::STARTED;
    }
}
