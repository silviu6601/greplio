<?php

namespace App\Models;

use App\Constants\GreplioVisual;
use App\Constants\LocationStatus;
use App\Services\Greplio\LocationDeletionCleanupService;
use App\Services\Greplio\LocationInitialSetupSyncService;
use Database\Factories\LocationFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;

class Location extends Model implements HasMedia
{
    /** @use HasFactory<LocationFactory> */
    use HasFactory;

    use InteractsWithMedia;

    protected $fillable = [
        'tenant_id',
        'uuid',
        'name',
        'slug',
        'phone',
        'website_url',
        'address_line_1',
        'address_line_2',
        'formatted_address',
        'city',
        'state',
        'postal_code',
        'country',
        'timezone',
        'latitude',
        'longitude',
        'google_maps_url',
        'address_components',
        'region',
        'status',
        'visual_use_business_profile',
        'visual_mood',
        'visual_environment',
        'visual_notes',
    ];

    protected $attributes = [
        'status' => LocationStatus::ACTIVE,
    ];

    protected function casts(): array
    {
        return [
            'latitude' => 'float',
            'longitude' => 'float',
            'address_components' => 'array',
            'visual_use_business_profile' => 'boolean',
        ];
    }

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection(GreplioVisual::COLLECTION_LOCATION_IMAGES);
    }

    protected static function booted(): void
    {
        static::deleting(function (Location $location): void {
            static::created(function (Location $location): void {
                if (! config('greplio.auto_setup_sync_enabled', true)) {
                    return;
                }
                dispatch(function () use ($location) {
                    app(LocationInitialSetupSyncService::class)->dispatch($location, 'auto_location_created');
                });
            });
            app(LocationDeletionCleanupService::class)->cleanup($location);
        });
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function externalLocationIdentities(): HasMany
    {
        return $this->hasMany(ExternalLocationIdentity::class);
    }

    public function socialWorkspaces(): HasMany
    {
        return $this->hasMany(SocialWorkspace::class);
    }

    public function locationSocialDestinations(): HasMany
    {
        return $this->hasMany(LocationSocialDestination::class);
    }

    public function userAssignments(): HasMany
    {
        return $this->hasMany(LocationUserAssignment::class);
    }

    public function assignedUsers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'location_user_assignments')
            ->withPivot([
                'id',
                'tenant_id',
                'assignment_role',
                'receives_alerts',
                'receives_tasks',
                'receives_reports',
                'is_primary',
                'created_by_user_id',
            ])
            ->withTimestamps();
    }

    public function teamAssignments(): HasMany
    {
        return $this->hasMany(LocationTeamAssignment::class);
    }

    public function locationGroups(): BelongsToMany
    {
        return $this->belongsToMany(LocationGroup::class, 'location_group_locations', 'location_id', 'group_id')
            ->withPivot(['tenant_id'])
            ->withTimestamps();
    }

    public function assignedTeams(): BelongsToMany
    {
        return $this->belongsToMany(Team::class, 'location_team_assignments')
            ->withPivot([
                'id',
                'tenant_id',
                'assignment_role',
                'receives_alerts',
                'receives_tasks',
                'receives_reports',
                'is_primary',
                'created_by_user_id',
            ])
            ->withTimestamps();
    }

    public function monitoringSetting(): HasOne
    {
        return $this->hasOne(LocationMonitoringSetting::class);
    }

    public function reviewSyncRuns(): HasMany
    {
        return $this->hasMany(ReviewSyncRun::class);
    }

    public function reviews(): HasMany
    {
        return $this->hasMany(Review::class);
    }

    public function reviewRiskAlerts(): HasMany
    {
        return $this->hasMany(ReviewRiskAlert::class);
    }

    public function reviewReplyDrafts(): HasMany
    {
        return $this->hasMany(ReviewReplyDraft::class);
    }

    public function reviewReportabilityAnalyses(): HasMany
    {
        return $this->hasMany(ReviewReportabilityAnalysis::class);
    }

    public function reviewTraining(): HasOne
    {
        return $this->hasOne(ReviewTraining::class);
    }

    public function reviewReminder(): HasOne
    {
        return $this->hasOne(ReviewReminder::class);
    }

    public function reviewRequestAssets(): HasMany
    {
        return $this->hasMany(ReviewRequestAsset::class);
    }

    public function reviewRequestTemplates(): HasMany
    {
        return $this->hasMany(ReviewRequestTemplate::class);
    }

    public function reviewRequestCampaigns(): HasMany
    {
        return $this->hasMany(ReviewRequestCampaign::class);
    }

    public function reviewRequestRecipients(): HasMany
    {
        return $this->hasMany(ReviewRequestRecipient::class);
    }

    public function reviewRequestCampaignRecipients(): HasMany
    {
        return $this->hasMany(ReviewRequestCampaignRecipient::class);
    }

    public function reputationTasks(): HasMany
    {
        return $this->hasMany(ReputationTask::class);
    }

    public function locationSeoSnapshots(): HasMany
    {
        return $this->hasMany(LocationSeoSnapshot::class);
    }

    public function locationBusinessPosts(): HasMany
    {
        return $this->hasMany(LocationBusinessPost::class);
    }

    public function locationSeoEventOpportunities(): HasMany
    {
        return $this->hasMany(LocationSeoEventOpportunity::class);
    }

    public function locationGrowthPlan(): HasOne
    {
        return $this->hasOne(LocationGrowthPlan::class);
    }

    public function locationSeoSuggestions(): HasMany
    {
        return $this->hasMany(LocationSeoSuggestion::class);
    }

    public function locationSeoProviderTasks(): HasMany
    {
        return $this->hasMany(LocationSeoProviderTask::class);
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    public function latestSetupSyncRun()
    {
        return $this->hasOne(LocationInitialSetupSyncRun::class)->latestOfMany();
    }
}
