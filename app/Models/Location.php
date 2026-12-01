<?php

namespace App\Models;

use App\Constants\GoogleConnectionStatus;
use Database\Factories\LocationFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Str;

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

    public function formattedGoogleAddress(): ?string
    {
        return self::formatGoogleAddress($this->google_location_address);
    }

    public static function formatGoogleAddress(?string $address): ?string
    {
        if (blank($address)) {
            return null;
        }

        $segments = collect(explode(',', (string) $address))
            ->map(static fn (string $segment): string => trim((string) preg_replace('/\s+/', ' ', $segment)))
            ->filter()
            ->values();

        $normalised = $segments->map(static function (string $segment): string {
            $value = Str::lower($segment);

            return match ($value) {
                'usa', 'united states', 'united states of america' => 'us',
                default => $value,
            };
        });

        $segments = $segments->reject(static function (string $segment, int $index) use ($normalised): bool {
            $current = $normalised[$index];

            return $normalised->slice($index + 1)->contains(
                static fn (string $later): bool => $later === $current
                    || Str::contains(" {$later} ", " {$current} "),
            );
        });

        return $segments->isEmpty() ? null : $segments->implode(', ');
    }
}
