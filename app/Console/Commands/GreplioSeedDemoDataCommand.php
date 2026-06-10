<?php

namespace App\Console\Commands;

use App\Constants\AlertNotificationChannel;
use App\Constants\AlertNotificationDeliveryStatus;
use App\Constants\GreplioAlertSeverity;
use App\Constants\GreplioAlertStatus;
use App\Constants\GreplioAlertType;
use App\Constants\ReportLocationScope;
use App\Constants\ReportPeriodType;
use App\Constants\ReputationTaskStatus;
use App\Constants\ReputationTaskType;
use App\Constants\ReviewReplyDraftStatus;
use App\Constants\ReviewRequestAssetStatus;
use App\Constants\ReviewRequestAssetType;
use App\Constants\ReviewRequestCampaignStatus;
use App\Constants\ReviewRequestChannel;
use App\Constants\ReviewRequestChannelPreference;
use App\Constants\ReviewRequestRecipientSource;
use App\Constants\ReviewRequestRecipientStatus;
use App\Constants\ReviewRequestTemplateStatus;
use App\Constants\ReviewRiskAlertStatus;
use App\Constants\ReviewRiskCategory;
use App\Constants\ReviewRiskSeverity;
use App\Constants\ReviewSentiment;
use App\Constants\ReviewSyncStatus;
use App\Constants\TenancyPermissionConstants;
use App\Models\AlertNotificationDelivery;
use App\Models\AlertNotificationPreference;
use App\Models\BusinessProfileSnapshot;
use App\Models\BusinessProfileSyncRun;
use App\Models\ExternalLocationIdentity;
use App\Models\GreplioAlert;
use App\Models\Location;
use App\Models\LocationUserAssignment;
use App\Models\Permission;
use App\Models\ReputationTask;
use App\Models\Review;
use App\Models\ReviewReplyDraft;
use App\Models\ReviewRequestAsset;
use App\Models\ReviewRequestCampaign;
use App\Models\ReviewRequestCampaignRecipient;
use App\Models\ReviewRequestRecipient;
use App\Models\ReviewRequestSendingSetting;
use App\Models\ReviewRequestTemplate;
use App\Models\ReviewRiskAlert;
use App\Models\ReviewSyncRun;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WeeklyReport;
use App\Models\WeeklyReportDelivery;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

#[Signature('greplio:seed-demo-data {--tenant= : Existing tenant id, uuid, or domain/slug} {--create-tenant : Create a safe Greplio demo tenant when no tenant is supplied} {--email= : Owner/admin email when creating the demo tenant} {--reset : Delete only previously-created Greplio demo data for the selected tenant} {--dry-run : Show intended changes without writing records} {--json : Emit machine-readable JSON}')]
#[Description('Seed safe Greplio staging demo data without external API calls or real notifications.')]
class GreplioSeedDemoDataCommand extends Command
{
    private const BATCH = 'greplio-staging-demo-v1';

    /**
     * @var array<string, int|string|bool|null>
     */
    private array $summary = [];

    public function handle(): int
    {
        if (filled($this->option('tenant')) && (bool) $this->option('create-tenant')) {
            return $this->finish(1, 'Use either --tenant or --create-tenant, not both.');
        }

        $tenant = $this->resolveTenant();

        if ($tenant === null && ! (bool) $this->option('create-tenant')) {
            return $this->finish(1, 'Select an existing tenant with --tenant or explicitly pass --create-tenant.');
        }

        if ((bool) $this->option('dry-run')) {
            return $this->finish(0, 'Dry run only. No records were written.', [
                'tenant_selected' => $tenant?->id,
                'would_create_tenant' => $tenant === null,
                'would_reset' => (bool) $this->option('reset'),
                'would_seed' => ! (bool) $this->option('reset'),
            ]);
        }

        DB::transaction(function () use (&$tenant): void {
            $tenant ??= $this->createDemoTenant();

            if ((bool) $this->option('reset')) {
                $this->summary = $this->resetDemoData($tenant);

                return;
            }

            $this->summary = $this->seedTenant($tenant);
        });

        return $this->finish(0, (bool) $this->option('reset') ? 'Greplio demo data reset complete.' : 'Greplio demo data seeded.', [
            'tenant_id' => $tenant?->id,
            ...$this->summary,
        ]);
    }

    private function resolveTenant(): ?Tenant
    {
        $identifier = $this->option('tenant');

        if (! filled($identifier)) {
            return null;
        }

        $identifier = (string) $identifier;
        $primaryKey = (new Tenant)->getKeyName();
        $query = Tenant::query()
            ->where('uuid', $identifier)
            ->orWhere('domain', (string) $identifier)
            ->when(ctype_digit($identifier), fn ($query) => $query->orWhere($primaryKey, $identifier));

        return $query->first();
    }

    private function createDemoTenant(): Tenant
    {
        $tenant = Tenant::query()->updateOrCreate([
            'domain' => 'greplio-staging-demo',
        ], [
            'name' => 'Greplio Staging Demo Workspace',
            'uuid' => 'greplio-staging-demo-workspace',
            'is_name_auto_generated' => false,
        ]);

        $this->ownerUser($tenant);

        return $tenant;
    }

    /**
     * @return array<string, int|string|bool|null>
     */
    private function seedTenant(Tenant $tenant): array
    {
        $owner = $this->ownerUser($tenant);
        $locationManager = $this->demoUser($tenant, 'demo-location-manager@greplio.test', 'Demo Location Manager');
        $regionalManager = $this->demoUser($tenant, 'demo-regional-manager@greplio.test', 'Demo Regional Manager');
        $readOnlyUser = $this->demoUser($tenant, 'demo-compliance@greplio.test', 'Demo Compliance Reviewer');
        $locations = [];

        $this->settings($tenant, $owner);
        $this->preferences($tenant);

        foreach ($this->locations() as $index => $locationData) {
            $location = $this->location($tenant, $locationData, $index);
            $locations[] = $location;
            $identity = $this->identity($location, $index);
            $this->businessProfile($location, $identity, $index);
            $reviews = $this->reviews($location, $identity, $index);
            $this->reviewSync($location, $identity, count($reviews));
            $riskAlerts = $this->riskAlerts($reviews);
            $drafts = $this->replyDrafts($reviews);
            $asset = $this->asset($location);
            $this->tasks($location, $owner, $reviews, $index);
            $this->alerts($location, $owner, $riskAlerts, $drafts, $index);

            if ($index === 0) {
                $this->reviewRequestFlow($location, $owner, $asset);
            }
        }

        $this->assignments($tenant, $locations, $owner, $locationManager, $regionalManager, $readOnlyUser);
        $this->weeklyReport($tenant, $owner, $locations);

        return [
            'locations' => count($locations),
            'reviews' => Review::query()->where('tenant_id', $tenant->id)->where('external_review_id', 'like', 'greplio-demo-%')->count(),
            'tasks' => ReputationTask::query()->where('tenant_id', $tenant->id)->where('source_key', 'like', 'greplio-demo:%')->count(),
            'notifications' => AlertNotificationDelivery::query()->where('tenant_id', $tenant->id)->where('metadata->demo_seed_batch', self::BATCH)->count(),
        ];
    }

    private function ownerUser(Tenant $tenant): User
    {
        $email = (string) ($this->option('email') ?: 'demo-owner@greplio.test');

        return $this->demoUser($tenant, $email, 'Greplio Demo Owner', true);
    }

    private function demoUser(Tenant $tenant, string $email, string $name, bool $admin = false): User
    {
        $user = User::query()->updateOrCreate([
            'email' => $email,
        ], [
            'name' => $name,
            'password' => Hash::make(Str::random(40)),
        ]);

        $user->forceFill(['email_verified_at' => now()])->save();

        if (! $tenant->users()->whereKey($user->id)->exists()) {
            $tenant->users()->attach($user);
        }

        if ($admin) {
            $tenantUser = $user->tenants()->where('tenant_id', $tenant->id)->first()?->pivot;

            foreach ($this->demoPermissions() as $permission) {
                Permission::findOrCreate($permission, 'web');
                $tenantUser?->givePermissionTo($permission);
            }
        }

        return $user;
    }

    /**
     * @return array<int, string>
     */
    private function demoPermissions(): array
    {
        return [
            TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_CREATE_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_UPDATE_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_MANAGE_LOCATION_IDENTITIES,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_MANAGE_LOCATION_ASSIGNMENTS,
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEWS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_SYNCS,
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEW_REQUESTS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_REQUESTS,
            TenancyPermissionConstants::PERMISSION_SEND_REVIEW_REQUESTS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_REQUEST_SETTINGS,
            TenancyPermissionConstants::PERMISSION_INVITE_MEMBERS,
            TenancyPermissionConstants::PERMISSION_MANAGE_TEAM,
        ];
    }

    private function settings(Tenant $tenant, User $owner): void
    {
        ReviewRequestSendingSetting::query()->updateOrCreate([
            'tenant_id' => $tenant->id,
        ], [
            'email_enabled' => true,
            'sms_enabled' => false,
            'slack_enabled' => false,
            'teams_enabled' => false,
            'smtp_host' => 'smtp.demo.invalid',
            'smtp_port' => 2525,
            'from_name' => 'Greplio Demo',
            'from_email' => 'reviews@greplio.test',
            'compliance_acknowledged_at' => now(),
            'compliance_acknowledged_by_user_id' => $owner->id,
            'metadata' => $this->metadata(['safe_state' => 'email_configured_external_channels_missing']),
        ]);
    }

    private function preferences(Tenant $tenant): void
    {
        foreach ([AlertNotificationChannel::IN_APP => true, AlertNotificationChannel::EMAIL => false, AlertNotificationChannel::SLACK => false, AlertNotificationChannel::TEAMS => false] as $channel => $enabled) {
            foreach ([GreplioAlertType::RISKY_REVIEW_DETECTED, GreplioAlertType::TASK_OVERDUE, GreplioAlertType::WEEKLY_REPORT] as $alertType) {
                AlertNotificationPreference::query()->updateOrCreate([
                    'tenant_id' => $tenant->id,
                    'user_id' => null,
                    'channel' => $channel,
                    'alert_type' => $alertType,
                ], [
                    'enabled' => $enabled,
                    'destination' => null,
                    'metadata' => $this->metadata(['safe_state' => $enabled ? 'configured' : 'missing']),
                ]);
            }
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function locations(): array
    {
        return [
            ['name' => 'Healthy location', 'rating' => [5, 5, 5, 4, 4], 'city' => 'Austin', 'state' => 'TX', 'region' => 'Central'],
            ['name' => 'Watch location', 'rating' => [5, 4, 3, 3, 2], 'city' => 'Denver', 'state' => 'CO', 'region' => 'Mountain'],
            ['name' => 'At-risk location', 'rating' => [3, 2, 2, 1, 1], 'city' => 'Portland', 'state' => 'OR', 'region' => 'West'],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function location(Tenant $tenant, array $data, int $index): Location
    {
        $slug = 'greplio-demo-'.Str::slug((string) $data['name']);

        return Location::query()->updateOrCreate([
            'tenant_id' => $tenant->id,
            'slug' => $slug,
        ], [
            'uuid' => 'greplio-demo-location-'.$tenant->id.'-'.$index,
            'name' => (string) $data['name'],
            'phone' => '555-020'.$index,
            'website_url' => 'https://demo.greplio.test/'.$slug,
            'address_line_1' => (100 + $index).' Demo QA Ave',
            'formatted_address' => (100 + $index).' Demo QA Ave, '.$data['city'].', '.$data['state'].' 1000'.$index.', USA',
            'city' => (string) $data['city'],
            'state' => (string) $data['state'],
            'postal_code' => '1000'.$index,
            'country' => 'US',
            'timezone' => 'America/New_York',
            'latitude' => 30.0 + $index,
            'longitude' => -97.0 - $index,
            'google_maps_url' => 'https://maps.example.test/'.$slug,
            'address_components' => [['types' => ['locality'], 'long_name' => $data['city'], 'short_name' => $data['city']]],
            'region' => (string) $data['region'],
            'status' => 'active',
        ]);
    }

    private function identity(Location $location, int $index): ExternalLocationIdentity
    {
        return ExternalLocationIdentity::query()->updateOrCreate([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'provider_slug' => 'google',
            'provider_location_id' => 'greplio-demo-place-'.$index,
        ], [
            'external_id_type' => 'place_id',
            'external_id_value' => 'greplio-demo-place-'.$index,
            'place_id' => 'greplio-demo-place-'.$index,
            'cid' => '90000000000000000'.$index,
            'maps_url' => $location->google_maps_url,
            'profile_url' => 'https://business.example.test/'.$location->slug,
            'metadata' => $this->metadata(),
            'last_verified_at' => now()->subDays($index + 1),
        ]);
    }

    private function businessProfile(Location $location, ExternalLocationIdentity $identity, int $index): void
    {
        $snapshot = BusinessProfileSnapshot::query()->updateOrCreate([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'provider_slug' => 'google',
        ], [
            'external_location_identity_id' => $identity->id,
            'business_name' => $location->name,
            'rating' => [4.8, 3.6, 2.2][$index],
            'review_count' => [142, 54, 19][$index],
            'rating_distribution' => [5 => 10, 4 => 4, 3 => 2, 2 => 1, 1 => $index],
            'primary_category' => 'Service business',
            'additional_categories' => ['Demo QA'],
            'address' => $location->formatted_address,
            'phone' => $location->phone,
            'website' => $location->website_url,
            'domain' => 'demo.greplio.test',
            'work_hours' => ['monday' => '09:00-17:00'],
            'description' => 'Safe staging demo profile snapshot.',
            'total_photos' => 8 + $index,
            'is_claimed' => true,
            'latitude' => $location->latitude,
            'longitude' => $location->longitude,
            'raw_payload' => $this->metadata(),
            'synced_at' => now()->subDays($index + 1),
        ]);

        BusinessProfileSyncRun::query()->updateOrCreate([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'provider_slug' => 'google',
            'raw_task_id' => 'greplio-demo-profile-'.$location->id,
        ], [
            'external_location_identity_id' => $identity->id,
            'business_profile_snapshot_id' => $snapshot->id,
            'status' => ReviewSyncStatus::COMPLETED,
            'started_at' => now()->subHours(6),
            'finished_at' => now()->subHours(5),
            'metadata' => $this->metadata(),
        ]);
    }

    /**
     * @return array<int, Review>
     */
    private function reviews(Location $location, ExternalLocationIdentity $identity, int $locationIndex): array
    {
        $reviews = [];

        foreach ($this->locations()[$locationIndex]['rating'] as $index => $rating) {
            $isAnswered = $index === 0 || ($locationIndex === 0 && $index === 1);
            $reviews[] = Review::query()->updateOrCreate([
                'tenant_id' => $location->tenant_id,
                'location_id' => $location->id,
                'provider_slug' => 'google',
                'external_review_id' => 'greplio-demo-'.$locationIndex.'-'.$index,
            ], [
                'external_location_identity_id' => $identity->id,
                'review_url' => 'https://reviews.example.test/greplio-demo-'.$locationIndex.'-'.$index,
                'reviewer_name' => ['Avery Stone', 'Jordan Lee', 'Taylor Brooks', 'Casey Morgan', 'Riley Chen'][$index],
                'reviewer_profile_url' => 'https://profiles.example.test/greplio-demo-'.$locationIndex.'-'.$index,
                'rating' => $rating,
                'rating_max' => 5,
                'review_text' => $rating <= 2 ? 'Demo customer reported a service concern that needs follow-up.' : 'Demo customer shared useful staging feedback.',
                'reviewed_at' => now()->subDays($index < 3 ? $index + 1 : 45 + $index),
                'owner_reply_text' => $isAnswered ? 'Thank you for sharing your experience with our team.' : null,
                'owner_replied_at' => $isAnswered ? now()->subDay() : null,
                'is_answered' => $isAnswered,
                'has_owner_answer' => $isAnswered,
                'sentiment' => $rating >= 4 ? ReviewSentiment::POSITIVE : ($rating === 3 ? ReviewSentiment::NEUTRAL : ReviewSentiment::NEGATIVE),
                'is_risky' => $rating <= 2,
                'risk_score' => $rating <= 1 ? 88 : ($rating === 2 ? 64 : null),
                'synced_at' => now()->subHours($index + 1),
                'raw_payload' => $this->metadata(),
            ]);
        }

        return $reviews;
    }

    private function reviewSync(Location $location, ExternalLocationIdentity $identity, int $reviewsFound): void
    {
        ReviewSyncRun::query()->updateOrCreate([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'provider_slug' => 'google',
            'raw_task_id' => 'greplio-demo-review-sync-'.$location->id,
        ], [
            'external_location_identity_id' => $identity->id,
            'status' => ReviewSyncStatus::COMPLETED,
            'started_at' => now()->subHours(4),
            'finished_at' => now()->subHours(3),
            'requested_depth' => 25,
            'reviews_found' => $reviewsFound,
            'new_reviews_count' => $reviewsFound,
            'metadata' => $this->metadata(),
        ]);
    }

    /**
     * @param  array<int, Review>  $reviews
     * @return array<int, ReviewRiskAlert>
     */
    private function riskAlerts(array $reviews): array
    {
        $alerts = [];

        foreach ($reviews as $review) {
            if (! $review->is_risky) {
                continue;
            }

            $alerts[] = ReviewRiskAlert::query()->updateOrCreate([
                'tenant_id' => $review->tenant_id,
                'review_id' => $review->id,
                'alert_key' => 'greplio-demo-risk-'.$review->external_review_id,
            ], [
                'location_id' => $review->location_id,
                'category' => $review->rating <= 2 ? ReviewRiskCategory::LOW_RATING : ReviewRiskCategory::RISKY_KEYWORD,
                'matched_keyword' => $review->rating <= 1 ? 'unsafe' : null,
                'status' => $review->rating <= 1 ? ReviewRiskAlertStatus::OPEN : ReviewRiskAlertStatus::RESOLVED,
                'severity' => $review->rating <= 1 ? ReviewRiskSeverity::HIGH : ReviewRiskSeverity::MEDIUM,
                'risk_score' => $review->risk_score ?? 50,
                'metadata' => $this->metadata(),
            ]);
        }

        return $alerts;
    }

    /**
     * @param  array<int, Review>  $reviews
     * @return array<int, ReviewReplyDraft>
     */
    private function replyDrafts(array $reviews): array
    {
        $drafts = [];

        foreach ($reviews as $review) {
            if ($review->is_answered) {
                continue;
            }

            $drafts[] = ReviewReplyDraft::query()->updateOrCreate([
                'tenant_id' => $review->tenant_id,
                'review_id' => $review->id,
            ], [
                'location_id' => $review->location_id,
                'status' => $review->is_risky ? ReviewReplyDraftStatus::NEEDS_APPROVAL : ReviewReplyDraftStatus::APPROVED,
                'draft_text' => 'Hi there, thank you for the feedback. We will review this with the local team.',
                'generator_slug' => 'local-demo',
                'metadata' => $this->metadata(['is_risky' => $review->is_risky]),
                'approved_at' => $review->is_risky ? null : now()->subHours(2),
                'published_at' => $review->is_risky ? null : now()->subHour(),
                'external_publish_reference' => $review->is_risky ? null : 'manual-demo',
                'publish_metadata' => $review->is_risky ? null : $this->metadata(['safe_state' => 'manual_published']),
            ]);
        }

        return $drafts;
    }

    private function asset(Location $location): ReviewRequestAsset
    {
        return ReviewRequestAsset::query()->updateOrCreate([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'asset_type' => ReviewRequestAssetType::FRONT_DESK_SIGN,
            'review_link' => 'https://reviews.example.test/'.$location->slug,
        ], [
            'status' => ReviewRequestAssetStatus::ACTIVE,
            'is_default' => true,
            'custom_message' => ReviewRequestAsset::SAFE_DEFAULT_MESSAGE,
            'qr_payload' => 'greplio-demo-qr:'.$location->slug,
            'metadata' => $this->metadata(),
        ]);
    }

    /**
     * @param  array<int, Review>  $reviews
     */
    private function tasks(Location $location, User $owner, array $reviews, int $index): void
    {
        foreach ([
            [ReputationTaskStatus::OPEN, 'Reply to unanswered demo reviews', now()->addDays(2), null, false],
            [ReputationTaskStatus::OVERDUE, 'Escalate overdue service recovery', now()->subDays(2), null, true],
            [ReputationTaskStatus::COMPLETED, 'Place QR review sign', now()->subDay(), now()->subHours(3), false],
        ] as $taskIndex => [$status, $title, $dueAt, $completedAt, $escalated]) {
            ReputationTask::query()->updateOrCreate([
                'tenant_id' => $location->tenant_id,
                'location_id' => $location->id,
                'source_key' => 'greplio-demo:task:'.$location->id.':'.$taskIndex,
            ], [
                'task_type' => $taskIndex === 2 ? ReputationTaskType::PRINT_REVIEW_QR_SIGN : ReputationTaskType::REPLY_TO_REVIEWS,
                'status' => $status,
                'title' => $title,
                'description' => 'Safe staging demo task for browser QA.',
                'due_at' => $dueAt,
                'completed_at' => $completedAt,
                'completed_by_user_id' => $completedAt === null ? null : $owner->id,
                'assigned_to_user_id' => $owner->id,
                'source' => 'system',
                'metadata' => $this->metadata(['review_count' => count($reviews), 'escalated' => $escalated, 'location_index' => $index]),
            ]);
        }
    }

    /**
     * @param  array<int, ReviewRiskAlert>  $riskAlerts
     * @param  array<int, ReviewReplyDraft>  $drafts
     */
    private function alerts(Location $location, User $owner, array $riskAlerts, array $drafts, int $index): void
    {
        foreach ([
            [GreplioAlertSeverity::INFO, AlertNotificationDeliveryStatus::SENT, GreplioAlertStatus::RESOLVED],
            [GreplioAlertSeverity::WARNING, AlertNotificationDeliveryStatus::SKIPPED, GreplioAlertStatus::ACKNOWLEDGED],
            [GreplioAlertSeverity::CRITICAL, AlertNotificationDeliveryStatus::FAILED, GreplioAlertStatus::PENDING],
        ] as $alertIndex => [$severity, $deliveryStatus, $status]) {
            $alert = GreplioAlert::query()->updateOrCreate([
                'tenant_id' => $location->tenant_id,
                'alert_key' => 'greplio-demo-alert-'.$location->id.'-'.$alertIndex,
            ], [
                'location_id' => $location->id,
                'review_risk_alert_id' => $riskAlerts[0]->id ?? null,
                'review_reply_draft_id' => $drafts[0]->id ?? null,
                'alert_type' => $alertIndex === 0 ? GreplioAlertType::NEW_REVIEW_DETECTED : GreplioAlertType::RISKY_REVIEW_DETECTED,
                'status' => $status,
                'severity' => $severity,
                'title' => 'Demo notification '.$alertIndex,
                'message' => 'Sanitized staging notification example.',
                'metadata' => $this->metadata(['location_index' => $index]),
                'resolved_at' => $status === GreplioAlertStatus::RESOLVED ? now()->subHour() : null,
            ]);

            AlertNotificationDelivery::query()->updateOrCreate([
                'tenant_id' => $location->tenant_id,
                'greplio_alert_id' => $alert->id,
                'channel' => AlertNotificationChannel::IN_APP,
            ], [
                'user_id' => $owner->id,
                'status' => $deliveryStatus,
                'destination_snapshot' => 'in_app:user:demo',
                'error_message' => $deliveryStatus === AlertNotificationDeliveryStatus::FAILED ? 'Demo sanitized failure reason.' : null,
                'metadata' => $this->metadata(['safe_state' => $deliveryStatus]),
                'sent_at' => $deliveryStatus === AlertNotificationDeliveryStatus::SENT ? now()->subMinutes(30) : null,
            ]);
        }
    }

    private function reviewRequestFlow(Location $location, User $owner, ReviewRequestAsset $asset): void
    {
        $template = ReviewRequestTemplate::query()->updateOrCreate([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'channel' => ReviewRequestChannel::EMAIL,
            'name' => 'Greplio staging demo template',
        ], [
            'subject' => 'How was your visit to {{Location Name}}?',
            'body' => ReviewRequestTemplate::SAFE_DEFAULT_BODY,
            'status' => ReviewRequestTemplateStatus::ACTIVE,
            'is_default' => true,
            'metadata' => $this->metadata(),
        ]);

        $campaign = ReviewRequestCampaign::query()->updateOrCreate([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'name' => 'Greplio staging demo campaign',
        ], [
            'review_request_template_id' => $template->id,
            'review_request_asset_id' => $asset->id,
            'channel' => ReviewRequestChannel::EMAIL,
            'status' => ReviewRequestCampaignStatus::COMPLETED,
            'subject' => $template->subject,
            'message_body' => $template->body,
            'review_url' => $asset->review_link,
            'review_url_source' => 'asset',
            'created_by_user_id' => $owner->id,
            'metadata' => $this->metadata(),
        ]);

        foreach ([ReviewRequestRecipientStatus::SENT, ReviewRequestRecipientStatus::SKIPPED, ReviewRequestRecipientStatus::FAILED] as $index => $status) {
            $recipient = ReviewRequestRecipient::query()->updateOrCreate([
                'tenant_id' => $location->tenant_id,
                'location_id' => $location->id,
                'email' => 'demo-recipient-'.$index.'@example.test',
            ], [
                'first_name' => 'Demo',
                'last_name' => 'Recipient '.$index,
                'channel_preference' => ReviewRequestChannelPreference::EMAIL,
                'email_consent' => $status !== ReviewRequestRecipientStatus::SKIPPED,
                'sms_consent' => false,
                'source' => ReviewRequestRecipientSource::DEMO,
                'consented_at' => now()->subDays(2),
                'metadata' => $this->metadata(),
            ]);

            ReviewRequestCampaignRecipient::query()->updateOrCreate([
                'campaign_id' => $campaign->id,
                'recipient_id' => $recipient->id,
            ], [
                'tenant_id' => $location->tenant_id,
                'location_id' => $location->id,
                'channel' => ReviewRequestChannel::EMAIL,
                'destination_email' => $recipient->email,
                'status' => $status,
                'skip_reason' => $status === ReviewRequestRecipientStatus::SKIPPED ? 'Demo skipped: missing safe consent.' : null,
                'failure_reason' => $status === ReviewRequestRecipientStatus::FAILED ? 'Demo failed: sanitized delivery error.' : null,
                'sent_at' => $status === ReviewRequestRecipientStatus::SENT ? now()->subDay() : null,
                'metadata' => $this->metadata(),
            ]);
        }
    }

    /**
     * @param  array<int, Location>  $locations
     */
    private function assignments(Tenant $tenant, array $locations, User $owner, User $locationManager, User $regionalManager, User $readOnlyUser): void
    {
        foreach ([[$locationManager, $locations[0], LocationUserAssignment::ROLE_LOCATION_MANAGER], [$regionalManager, $locations[0], LocationUserAssignment::ROLE_REGIONAL_MANAGER], [$regionalManager, $locations[1], LocationUserAssignment::ROLE_REGIONAL_MANAGER], [$readOnlyUser, $locations[2], LocationUserAssignment::ROLE_READ_ONLY]] as [$user, $location, $role]) {
            LocationUserAssignment::query()->updateOrCreate([
                'tenant_id' => $tenant->id,
                'location_id' => $location->id,
                'user_id' => $user->id,
            ], [
                'assignment_role' => $role,
                'receives_alerts' => true,
                'receives_tasks' => $role !== LocationUserAssignment::ROLE_READ_ONLY,
                'receives_reports' => true,
                'is_primary' => $role === LocationUserAssignment::ROLE_LOCATION_MANAGER,
                'created_by_user_id' => $owner->id,
            ]);
        }
    }

    /**
     * @param  array<int, Location>  $locations
     */
    private function weeklyReport(Tenant $tenant, User $owner, array $locations): void
    {
        $report = WeeklyReport::query()->updateOrCreate([
            'tenant_id' => $tenant->id,
            'period_type' => ReportPeriodType::WEEKLY,
            'period_start' => now()->startOfWeek()->toDateString(),
            'period_end' => now()->endOfWeek()->toDateString(),
            'location_scope_key' => 'greplio-demo',
        ], [
            'location_scope' => ReportLocationScope::SELECTED,
            'location_ids' => collect($locations)->pluck('id')->all(),
            'summary_text' => 'Greplio staging demo weekly report.',
            'metrics' => ['demo_seeded' => true, 'demo_seed_batch' => self::BATCH],
            'recommended_actions' => ['Review at-risk location', 'Close overdue tasks'],
            'generated_at' => now(),
        ]);

        foreach ([AlertNotificationDeliveryStatus::SENT, AlertNotificationDeliveryStatus::SKIPPED, AlertNotificationDeliveryStatus::FAILED] as $status) {
            WeeklyReportDelivery::query()->updateOrCreate([
                'weekly_report_id' => $report->id,
                'user_id' => $owner->id,
                'channel' => $status,
            ], [
                'tenant_id' => $tenant->id,
                'status' => $status,
                'destination_snapshot' => 'demo-recipient',
                'error_message' => $status === AlertNotificationDeliveryStatus::FAILED ? 'Demo sanitized failure reason.' : null,
                'metadata' => $this->metadata(),
                'sent_at' => $status === AlertNotificationDeliveryStatus::SENT ? now()->subHour() : null,
            ]);
        }
    }

    /**
     * @return array<string, int|string|bool|null>
     */
    private function resetDemoData(Tenant $tenant): array
    {
        $locationIds = Location::query()->where('tenant_id', $tenant->id)->where('slug', 'like', 'greplio-demo-%')->pluck('id');
        $reviewIds = Review::query()->where('tenant_id', $tenant->id)->where('external_review_id', 'like', 'greplio-demo-%')->pluck('id');
        $alertIds = GreplioAlert::query()->where('tenant_id', $tenant->id)->where('metadata->demo_seed_batch', self::BATCH)->pluck('id');
        $reportIds = WeeklyReport::query()->where('tenant_id', $tenant->id)->where('metrics->demo_seed_batch', self::BATCH)->pluck('id');
        $campaignIds = ReviewRequestCampaign::query()->where('tenant_id', $tenant->id)->where('metadata->demo_seed_batch', self::BATCH)->pluck('id');

        $deleted = 0;
        $deleted += WeeklyReportDelivery::query()->where('tenant_id', $tenant->id)->whereIn('weekly_report_id', $reportIds)->delete();
        $deleted += WeeklyReport::query()->whereKey($reportIds)->delete();
        $deleted += AlertNotificationDelivery::query()->where('tenant_id', $tenant->id)->whereIn('greplio_alert_id', $alertIds)->delete();
        $deleted += GreplioAlert::query()->whereKey($alertIds)->delete();
        $deleted += ReviewRequestCampaignRecipient::query()->where('tenant_id', $tenant->id)->whereIn('campaign_id', $campaignIds)->delete();
        $deleted += ReviewRequestCampaign::query()->whereKey($campaignIds)->delete();
        $deleted += ReviewRequestRecipient::query()->where('tenant_id', $tenant->id)->where('metadata->demo_seed_batch', self::BATCH)->delete();
        $deleted += ReviewRequestTemplate::query()->where('tenant_id', $tenant->id)->where('metadata->demo_seed_batch', self::BATCH)->delete();
        $deleted += ReviewRequestAsset::query()->where('tenant_id', $tenant->id)->where('metadata->demo_seed_batch', self::BATCH)->delete();
        $deleted += ReviewReplyDraft::query()->where('tenant_id', $tenant->id)->whereIn('review_id', $reviewIds)->delete();
        $deleted += ReviewRiskAlert::query()->where('tenant_id', $tenant->id)->whereIn('review_id', $reviewIds)->delete();
        $deleted += Review::query()->whereKey($reviewIds)->delete();
        $deleted += BusinessProfileSyncRun::query()->where('tenant_id', $tenant->id)->whereIn('location_id', $locationIds)->delete();
        $deleted += BusinessProfileSnapshot::query()->where('tenant_id', $tenant->id)->whereIn('location_id', $locationIds)->delete();
        $deleted += ReviewSyncRun::query()->where('tenant_id', $tenant->id)->whereIn('location_id', $locationIds)->delete();
        $deleted += ExternalLocationIdentity::query()->where('tenant_id', $tenant->id)->whereIn('location_id', $locationIds)->delete();
        $deleted += ReputationTask::query()->where('tenant_id', $tenant->id)->where('source_key', 'like', 'greplio-demo:%')->delete();
        $deleted += LocationUserAssignment::query()->where('tenant_id', $tenant->id)->whereIn('location_id', $locationIds)->delete();
        $deleted += Location::query()->whereKey($locationIds)->delete();
        $deleted += AlertNotificationPreference::query()->where('tenant_id', $tenant->id)->where('metadata->demo_seed_batch', self::BATCH)->delete();
        $deleted += ReviewRequestSendingSetting::query()->where('tenant_id', $tenant->id)->where('metadata->demo_seed_batch', self::BATCH)->delete();

        return ['deleted_records' => $deleted];
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function metadata(array $extra = []): array
    {
        return [
            'demo_seeded' => true,
            'demo_seed_batch' => self::BATCH,
        ] + $extra;
    }

    /**
     * @param  array<string, int|string|bool|null>  $context
     */
    private function finish(int $exitCode, string $message, array $context = []): int
    {
        if ((bool) $this->option('json')) {
            $this->line(json_encode([
                'status' => $exitCode === 0 ? 'ok' : 'fail',
                'message' => $message,
                'context' => $context,
            ], JSON_THROW_ON_ERROR));

            return $exitCode;
        }

        $exitCode === 0 ? $this->info($message) : $this->error($message);

        foreach ($context as $key => $value) {
            $this->line($key.': '.json_encode($value, JSON_THROW_ON_ERROR));
        }

        return $exitCode;
    }
}
