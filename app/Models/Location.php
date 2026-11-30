<?php

namespace App\Models;

use App\Constants\GoogleConnectionStatus;
use Database\Factories\LocationFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class Location extends Model
{
    /** @use HasFactory<LocationFactory> */
    use HasFactory;

    protected $fillable = [
        'tenant_id',
        'name',
        'bundle_team_id',
        'google_account_id',
        'google_location_id',
        'google_location_name',
        'google_location_address',
        'google_connection_status',
        'google_connected_at',
    ];

    protected function casts(): array
    {
        return [
            'google_connected_at' => 'datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class)
            ->withPivot(['id', 'tenant_id', 'access_level'])
            ->withTimestamps();
    }

    public function googleStatus(): GoogleConnectionStatus
    {
        return GoogleConnectionStatus::tryFrom((string) $this->google_connection_status)
            ?? GoogleConnectionStatus::NOT_CONNECTED;
    }

    public function isGoogleConnected(): bool
    {
        return $this->googleStatus() === GoogleConnectionStatus::CONNECTED
            && filled($this->google_location_id);
    }
}
