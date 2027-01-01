<?php

namespace App\Models;

use App\Constants\GoogleConnectionStatus;
use Database\Factories\LocationFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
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
        'search_language',
        'secondary_search_languages',
    ];

    protected function casts(): array
    {
        return [
            'google_connected_at' => 'datetime',
            'secondary_search_languages' => 'array',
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

    public function businessAiState(): HasOne
    {
        return $this->hasOne(BusinessAiState::class);
    }

    public function businessFacts(): HasMany
    {
        return $this->hasMany(BusinessFact::class);
    }

    public function businessAssessments(): HasMany
    {
        return $this->hasMany(BusinessAssessment::class);
    }

    public function businessGrowthPlans(): HasMany
    {
        return $this->hasMany(BusinessGrowthPlan::class);
    }

    public function growthOpportunities(): HasMany
    {
        return $this->hasMany(GrowthOpportunity::class);
    }

    public function growthOpportunityDecisions(): HasMany
    {
        return $this->hasMany(GrowthOpportunityDecision::class);
    }

    public function businessActions(): HasMany
    {
        return $this->hasMany(BusinessAction::class);
    }

    public function businessContentItems(): HasMany
    {
        return $this->hasMany(BusinessContentItem::class);
    }

    public function businessContentGenerations(): HasMany
    {
        return $this->hasMany(BusinessContentGeneration::class);
    }

    public function businessReviews(): HasMany
    {
        return $this->hasMany(BusinessReview::class);
    }

    public function businessReviewImports(): HasMany
    {
        return $this->hasMany(BusinessReviewImport::class);
    }

    public function reviewGrowthMaterials(): HasMany
    {
        return $this->hasMany(ReviewGrowthMaterial::class);
    }

    public function reviewGrowthReminders(): HasMany
    {
        return $this->hasMany(ReviewGrowthReminder::class);
    }

    public function weeklyManagerCycles(): HasMany
    {
        return $this->hasMany(WeeklyManagerCycle::class);
    }

    public function businessRequests(): HasMany
    {
        return $this->hasMany(BusinessRequest::class);
    }

    public function profileSnapshots(): HasMany
    {
        return $this->hasMany(ProfileSnapshot::class);
    }

    public function profileAudits(): HasMany
    {
        return $this->hasMany(ProfileAudit::class);
    }

    public function profileGuardScans(): HasMany
    {
        return $this->hasMany(ProfileGuardScan::class);
    }

    public function photoRequests(): HasMany
    {
        return $this->hasMany(PhotoRequest::class);
    }

    public function providerCostEvents(): HasMany
    {
        return $this->hasMany(ProviderCostEvent::class);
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
