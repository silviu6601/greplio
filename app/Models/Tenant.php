<?php

namespace App\Models;

use App\Services\SubscriptionService;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * @property bool $is_demo
 */
class Tenant extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'uuid',
        'is_name_auto_generated',
        'created_by',
        'domain',
        'operations_default_owner_user_id',
        'go_live_state',
        'go_live_at',
        'activation_started_at',
        'activation_completed_at',
        'setup_profile',
        'activation_progress',
        'is_demo',
    ];

    protected function casts(): array
    {
        return [
            'go_live_at' => 'datetime',
            'activation_started_at' => 'datetime',
            'activation_completed_at' => 'datetime',
            'activation_progress' => 'array',
            'is_demo' => 'boolean',
        ];
    }

    public function invitations(): HasMany
    {
        return $this->hasMany(Invitation::class);
    }

    public function operationsDefaultOwner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'operations_default_owner_user_id');
    }

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class)->using(TenantUser::class)->withPivot('id')->withTimestamps();
    }

    public function subscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class);
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    public function stripeData(): HasOne
    {
        return $this->hasOne(UserStripeData::class);
    }

    public function subscriptionProductMetadata()
    {
        /** @var SubscriptionService $subscriptionService */
        $subscriptionService = app(SubscriptionService::class);

        return $subscriptionService->getTenantSubscriptionProductMetadata($this);
    }

    public function roles(): HasMany
    {
        return $this->hasMany(Role::class);
    }

    public function address(): HasOne
    {
        return $this->hasOne(Address::class);
    }

    public function teams(): HasMany
    {
        return $this->hasMany(Team::class);
    }

    public function locations(): HasMany
    {
        return $this->hasMany(Location::class);
    }

    public function locationUserAssignments(): HasMany
    {
        return $this->hasMany(LocationUserAssignment::class);
    }

    public function locationTeamAssignments(): HasMany
    {
        return $this->hasMany(LocationTeamAssignment::class);
    }

    public function externalLocationIdentities(): HasMany
    {
        return $this->hasMany(ExternalLocationIdentity::class);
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

    public function brandVoiceSetting(): HasOne
    {
        return $this->hasOne(BrandVoiceSetting::class);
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

    public function reviewRequestSendingSetting(): HasOne
    {
        return $this->hasOne(ReviewRequestSendingSetting::class);
    }

    public function reputationTasks(): HasMany
    {
        return $this->hasMany(ReputationTask::class);
    }

    public function industryOnboardingSetting(): HasOne
    {
        return $this->hasOne(IndustryOnboardingSetting::class);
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

    public function locationGrowthPlans(): HasMany
    {
        return $this->hasMany(LocationGrowthPlan::class);
    }

    public function locationSeoSuggestions(): HasMany
    {
        return $this->hasMany(LocationSeoSuggestion::class);
    }

    public function locationSeoProviderTasks(): HasMany
    {
        return $this->hasMany(LocationSeoProviderTask::class);
    }
}
