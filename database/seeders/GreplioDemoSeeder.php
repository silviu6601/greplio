<?php

namespace Database\Seeders;

use App\Constants\AlertNotificationChannel;
use App\Constants\BrandVoiceResponseLength;
use App\Constants\BrandVoiceTone;
use App\Constants\GreplioAlertType;
use App\Constants\IndustryBusinessType;
use App\Constants\ReputationTaskStatus;
use App\Constants\ReputationTaskType;
use App\Constants\ReviewReplyDraftStatus;
use App\Constants\ReviewRequestAssetStatus;
use App\Constants\ReviewRequestAssetType;
use App\Constants\ReviewRequestCampaignStatus;
use App\Constants\ReviewRequestChannel;
use App\Constants\ReviewRequestChannelPreference;
use App\Constants\ReviewRequestRecipientSource;
use App\Constants\ReviewRequestTemplateStatus;
use App\Constants\ReviewRiskAlertStatus;
use App\Constants\ReviewRiskCategory;
use App\Constants\ReviewRiskSeverity;
use App\Constants\ReviewSentiment;
use App\Constants\ReviewSyncStatus;
use App\Constants\TenancyPermissionConstants;
use App\Models\ExternalLocationIdentity;
use App\Models\Location;
use App\Models\Permission;
use App\Models\ReputationTask;
use App\Models\Review;
use App\Models\ReviewReplyDraft;
use App\Models\ReviewRequestAsset;
use App\Models\ReviewRequestCampaign;
use App\Models\ReviewRequestRecipient;
use App\Models\ReviewRequestTemplate;
use App\Models\ReviewRiskAlert;
use App\Models\ReviewSyncRun;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\AlertNotificationPreferenceService;
use App\Services\Greplio\BrandVoiceSettingsService;
use App\Services\Greplio\IndustryOnboardingPackService;
use App\Services\Greplio\ReputationReportService;
use App\Services\Greplio\ReviewRequestAssetService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class GreplioDemoSeeder extends Seeder
{
    public function run(): void
    {
        $tenant = Tenant::query()->updateOrCreate([
            'domain' => 'greplio-demo',
        ], [
            'name' => 'Greplio Demo Workspace',
            'uuid' => 'greplio-demo-workspace',
            'is_name_auto_generated' => false,
        ]);

        $user = User::query()->updateOrCreate([
            'email' => 'demo@greplio.test',
        ], [
            'name' => 'Greplio Demo Manager',
            'password' => Hash::make('password'),
            'email_verified_at' => now(),
        ]);

        if (! $tenant->users()->whereKey($user->id)->exists()) {
            $tenant->users()->attach($user);
        }

        $this->assignDemoTenantPermissions($tenant, $user);
        $this->notificationPreferences($tenant);

        app(IndustryOnboardingPackService::class)->applyDefaultsToTenant($tenant, IndustryBusinessType::WELLNESS_CENTER);
        app(BrandVoiceSettingsService::class)->updateForTenant($tenant, [
            'tone' => BrandVoiceTone::WARM,
            'response_length_preference' => BrandVoiceResponseLength::MEDIUM,
            'approved_phrases' => ['Thank you for sharing your experience', 'We appreciate your honest feedback'],
            'forbidden_phrases' => ['we guarantee', 'free service for a review'],
            'compliance_notes' => 'Do not discuss private customer details. Keep replies factual and empathetic.',
            'default_apology_style' => 'Acknowledge concerns without admitting fault and invite a direct follow-up.',
        ]);

        $locations = [];

        foreach ($this->locationData() as $index => $locationData) {
            $location = $this->location($tenant, $locationData, $index);
            $locations[] = $location;
            $identity = $this->externalIdentity($location, $index);
            $reviews = $this->reviews($location, $identity, $index);

            $this->syncRun($location, $identity, count($reviews));
            $this->riskAlerts($reviews);
            $this->replyDrafts($reviews);
            $this->reviewRequestAsset($location);
            $this->reputationTasks($location, $user, $reviews);
        }

        $reportService = app(ReputationReportService::class);

        $reportService->generateWeeklyReport($tenant, now());

        if (isset($locations[0])) {
            $this->reviewRequestCampaignDemo($locations[0], $user);
            $reportService->generateDailyReport($tenant, now()->subDay(), [$locations[0]->id]);
        }

        if (count($locations) >= 2) {
            $reportService->generateMonthlyReport($tenant, now(), [
                $locations[0]->id,
                $locations[1]->id,
            ]);
        }
    }

    private function assignDemoTenantPermissions(Tenant $tenant, User $user): void
    {
        $tenantUser = $user->tenants()
            ->where('tenant_id', $tenant->id)
            ->first()
            ?->pivot;

        if ($tenantUser === null) {
            return;
        }

        foreach ($this->demoTenantPermissions() as $permission) {
            Permission::findOrCreate($permission, 'web');
            $tenantUser->givePermissionTo($permission);
        }
    }

    private function notificationPreferences(Tenant $tenant): void
    {
        $preferenceService = app(AlertNotificationPreferenceService::class);
        $channels = [
            AlertNotificationChannel::IN_APP => true,
            AlertNotificationChannel::EMAIL => false,
            AlertNotificationChannel::TELEGRAM => false,
            AlertNotificationChannel::WEB_PUSH => false,
            AlertNotificationChannel::CUSTOM_WEBHOOK => false,
        ];

        foreach ($channels as $channel => $enabled) {
            foreach (GreplioAlertType::TYPES as $alertType) {
                $preferenceService->updatePreference(
                    $tenant,
                    null,
                    $channel,
                    $alertType,
                    $enabled,
                    $channel === AlertNotificationChannel::CUSTOM_WEBHOOK ? 'https://hooks.example.test/greplio-demo' : null,
                    [
                        'source' => 'greplio-demo-seeder',
                    ],
                );
            }
        }
    }

    /**
     * @return array<int, string>
     */
    private function demoTenantPermissions(): array
    {
        return [
            TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_CREATE_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_UPDATE_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_DELETE_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_MANAGE_LOCATION_IDENTITIES,
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEWS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_SYNCS,
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEW_REQUESTS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_REQUESTS,
            TenancyPermissionConstants::PERMISSION_SEND_REVIEW_REQUESTS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_REQUEST_SETTINGS,
        ];
    }

    /**
     * @return array<int, array<string, float|string>>
     */
    private function locationData(): array
    {
        return [
            [
                'name' => 'Bright Harbor Wellness',
                'city' => 'Austin',
                'state' => 'TX',
                'region' => 'Central',
                'address' => '1200 Demo Lake Ave',
                'place_id' => 'ChIJDemoBrightHarborAustin01',
                'latitude' => 30.2672,
                'longitude' => -97.7431,
            ],
            [
                'name' => 'Northstar Dental Studio',
                'city' => 'Denver',
                'state' => 'CO',
                'region' => 'Mountain',
                'address' => '48 Sample Pine St',
                'place_id' => 'ChIJDemoNorthstarDenver02',
                'latitude' => 39.7392,
                'longitude' => -104.9903,
            ],
            [
                'name' => 'Elm & Ivy Spa',
                'city' => 'Portland',
                'state' => 'OR',
                'region' => 'West',
                'address' => '810 Fictional Market Rd',
                'place_id' => 'ChIJDemoElmIvyPortland03',
                'latitude' => 45.5152,
                'longitude' => -122.6784,
            ],
            [
                'name' => 'Summit Local Fitness',
                'city' => 'Charlotte',
                'state' => 'NC',
                'region' => 'Southeast',
                'address' => '33 Example Station Blvd',
                'place_id' => 'ChIJDemoSummitCharlotte04',
                'latitude' => 35.2271,
                'longitude' => -80.8431,
            ],
        ];
    }

    /**
     * @param  array<string, float|string>  $data
     */
    private function location(Tenant $tenant, array $data, int $index): Location
    {
        return Location::query()->updateOrCreate([
            'tenant_id' => $tenant->id,
            'slug' => Str::slug($data['name']),
        ], [
            'uuid' => 'greplio-demo-location-'.$index,
            'name' => $data['name'],
            'phone' => '555-010'.$index,
            'website_url' => 'https://demo.greplio.test/'.Str::slug($data['name']),
            'address_line_1' => $data['address'],
            'formatted_address' => $data['address'].', '.$data['city'].', '.$data['state'].' 1000'.$index.', USA',
            'city' => $data['city'],
            'state' => $data['state'],
            'postal_code' => '1000'.$index,
            'country' => 'US',
            'timezone' => 'America/New_York',
            'latitude' => $data['latitude'],
            'longitude' => $data['longitude'],
            'google_maps_url' => 'https://maps.google.com/?q=place_id:'.$data['place_id'],
            'address_components' => [
                [
                    'long_name' => $data['address'],
                    'short_name' => $data['address'],
                    'types' => ['street_address'],
                ],
                [
                    'long_name' => $data['city'],
                    'short_name' => $data['city'],
                    'types' => ['locality'],
                ],
                [
                    'long_name' => $data['state'],
                    'short_name' => $data['state'],
                    'types' => ['administrative_area_level_1'],
                ],
                [
                    'long_name' => 'United States',
                    'short_name' => 'US',
                    'types' => ['country'],
                ],
            ],
            'region' => $data['region'],
            'status' => 'active',
        ]);
    }

    private function externalIdentity(Location $location, int $index): ExternalLocationIdentity
    {
        $placeId = $this->locationData()[$index]['place_id'];

        return ExternalLocationIdentity::query()->updateOrCreate([
            'location_id' => $location->id,
            'provider_slug' => 'google',
            'provider_location_id' => $placeId,
        ], [
            'tenant_id' => $location->tenant_id,
            'external_id_type' => 'place_id',
            'external_id_value' => $placeId,
            'place_id' => $placeId,
            'cid' => '10000000000000000'.$index,
            'maps_url' => $location->google_maps_url,
            'profile_url' => 'https://business.example.test/greplio-demo-'.$index,
            'metadata' => [
                'source' => 'greplio-demo-seeder',
                'raw_safe_place_payload' => [
                    'place_id' => $placeId,
                    'name' => $location->name,
                    'formatted_address' => $location->formatted_address,
                    'geometry' => [
                        'location' => [
                            'lat' => $location->latitude,
                            'lng' => $location->longitude,
                        ],
                    ],
                    'url' => $location->google_maps_url,
                    'address_components' => $location->address_components,
                ],
            ],
            'last_verified_at' => now()->subDays($index + 1),
        ]);
    }

    /**
     * @return array<int, Review>
     */
    private function reviews(Location $location, ExternalLocationIdentity $identity, int $locationIndex): array
    {
        $reviews = [];

        foreach ($this->reviewData($locationIndex) as $reviewIndex => $reviewData) {
            $reviews[] = Review::query()->updateOrCreate([
                'tenant_id' => $location->tenant_id,
                'location_id' => $location->id,
                'provider_slug' => 'google',
                'external_review_id' => 'demo-'.$locationIndex.'-'.$reviewIndex,
            ], array_merge($reviewData, [
                'external_location_identity_id' => $identity->id,
                'review_url' => 'https://reviews.example.test/demo-'.$locationIndex.'-'.$reviewIndex,
                'reviewer_profile_url' => 'https://profiles.example.test/demo-reviewer-'.$locationIndex.'-'.$reviewIndex,
                'rating_max' => 5,
                'reviewed_at' => now()->subDays(($locationIndex * 4) + $reviewIndex + 1),
                'synced_at' => now()->subHours($reviewIndex + 1),
                'raw_payload' => [
                    'source' => 'greplio-demo-seeder',
                    'provider' => 'google',
                ],
            ]));
        }

        return $reviews;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function reviewData(int $locationIndex): array
    {
        return [
            [
                'reviewer_name' => 'Avery Stone',
                'rating' => 5,
                'review_text' => 'The team was welcoming, organized, and easy to work with.',
                'sentiment' => ReviewSentiment::POSITIVE,
                'is_answered' => true,
                'owner_reply_text' => 'Thank you for sharing your experience. We appreciate your honest feedback.',
                'owner_replied_at' => now()->subDays(1),
                'is_risky' => false,
                'risk_score' => null,
            ],
            [
                'reviewer_name' => 'Jordan Lee',
                'rating' => 4,
                'review_text' => 'Good visit overall. The front desk was helpful and the space was clean.',
                'sentiment' => ReviewSentiment::POSITIVE,
                'is_answered' => false,
                'owner_reply_text' => null,
                'owner_replied_at' => null,
                'is_risky' => false,
                'risk_score' => null,
            ],
            [
                'reviewer_name' => 'Taylor Brooks',
                'rating' => 3,
                'review_text' => 'Service was fine, but the wait time was longer than expected.',
                'sentiment' => ReviewSentiment::NEUTRAL,
                'is_answered' => false,
                'owner_reply_text' => null,
                'owner_replied_at' => null,
                'is_risky' => false,
                'risk_score' => null,
            ],
            [
                'reviewer_name' => 'Casey Morgan',
                'rating' => 2,
                'review_text' => 'I felt the process was unprofessional and confusing.',
                'sentiment' => ReviewSentiment::NEGATIVE,
                'is_answered' => false,
                'owner_reply_text' => null,
                'owner_replied_at' => null,
                'is_risky' => true,
                'risk_score' => 55,
            ],
            [
                'reviewer_name' => 'Riley Chen',
                'rating' => 1,
                'review_text' => $locationIndex % 2 === 0
                    ? 'This felt unsafe and I want a manager to follow up.'
                    : 'The appointment was missed and the communication was poor.',
                'sentiment' => ReviewSentiment::NEGATIVE,
                'is_answered' => false,
                'owner_reply_text' => null,
                'owner_replied_at' => null,
                'is_risky' => true,
                'risk_score' => 80,
            ],
        ];
    }

    private function syncRun(Location $location, ExternalLocationIdentity $identity, int $reviewsFound): void
    {
        ReviewSyncRun::query()->updateOrCreate([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'provider_slug' => 'google',
            'raw_task_id' => 'demo-sync-'.$location->id,
        ], [
            'external_location_identity_id' => $identity->id,
            'status' => ReviewSyncStatus::COMPLETED,
            'started_at' => now()->subHours(4),
            'finished_at' => now()->subHours(3),
            'requested_depth' => 25,
            'reviews_found' => $reviewsFound,
            'new_reviews_count' => $reviewsFound,
            'updated_reviews_count' => 0,
            'metadata' => [
                'source' => 'greplio-demo-seeder',
            ],
        ]);
    }

    /**
     * @param  array<int, Review>  $reviews
     */
    private function riskAlerts(array $reviews): void
    {
        foreach ($reviews as $review) {
            if (! $review->is_risky) {
                continue;
            }

            ReviewRiskAlert::query()->updateOrCreate([
                'tenant_id' => $review->tenant_id,
                'review_id' => $review->id,
                'alert_key' => 'demo-risk-'.$review->external_review_id,
            ], [
                'location_id' => $review->location_id,
                'category' => $review->rating <= 2 ? ReviewRiskCategory::LOW_RATING : ReviewRiskCategory::RISKY_KEYWORD,
                'matched_keyword' => str_contains(strtolower((string) $review->review_text), 'unsafe') ? 'unsafe' : null,
                'status' => ReviewRiskAlertStatus::OPEN,
                'severity' => $review->rating <= 1 ? ReviewRiskSeverity::HIGH : ReviewRiskSeverity::MEDIUM,
                'risk_score' => $review->risk_score ?? 50,
                'metadata' => [
                    'source' => 'greplio-demo-seeder',
                ],
            ]);
        }
    }

    /**
     * @param  array<int, Review>  $reviews
     */
    private function replyDrafts(array $reviews): void
    {
        foreach ($reviews as $review) {
            if ($review->is_answered) {
                continue;
            }

            ReviewReplyDraft::query()->updateOrCreate([
                'tenant_id' => $review->tenant_id,
                'review_id' => $review->id,
            ], [
                'location_id' => $review->location_id,
                'status' => $review->is_risky ? ReviewReplyDraftStatus::NEEDS_APPROVAL : ReviewReplyDraftStatus::DRAFT,
                'draft_text' => $review->is_risky
                    ? 'Hi there, thank you for sharing your feedback. We are sorry your experience did not meet expectations and would like to follow up directly.'
                    : 'Hi there, thank you for sharing your feedback. We appreciate your honest review.',
                'generator_slug' => 'local-deterministic',
                'metadata' => [
                    'source' => 'greplio-demo-seeder',
                    'is_risky' => $review->is_risky,
                ],
            ]);
        }
    }

    private function reviewRequestAsset(Location $location): void
    {
        $service = app(ReviewRequestAssetService::class);
        $reviewLink = 'https://reviews.example.test/'.$location->slug;

        ReviewRequestAsset::query()->updateOrCreate([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'asset_type' => ReviewRequestAssetType::FRONT_DESK_SIGN,
            'review_link' => $reviewLink,
        ], $service->normalizeData($location->tenant, $location, [
            'asset_type' => ReviewRequestAssetType::FRONT_DESK_SIGN,
            'status' => ReviewRequestAssetStatus::ACTIVE,
            'is_default' => true,
            'review_link' => $reviewLink,
            'custom_message' => ReviewRequestAsset::SAFE_DEFAULT_MESSAGE,
        ]));
    }

    /**
     * @param  array<int, Review>  $reviews
     */
    private function reputationTasks(Location $location, User $user, array $reviews): void
    {
        $taskData = [
            [
                'task_type' => ReputationTaskType::REPLY_TO_REVIEWS,
                'status' => ReputationTaskStatus::OPEN,
                'title' => 'Reply to unanswered reviews',
                'description' => 'Review recent unanswered feedback and send approved replies.',
                'due_at' => now()->addDays(2),
                'source_key' => 'demo:reply-to-reviews:'.$location->id,
            ],
            [
                'task_type' => ReputationTaskType::REVIEW_RISK_ALERTS,
                'status' => ReputationTaskStatus::IN_PROGRESS,
                'title' => 'Review open risk alerts',
                'description' => 'Triage risky reviews and decide follow-up steps.',
                'due_at' => now()->addDay(),
                'source_key' => 'demo:review-risk-alerts:'.$location->id,
            ],
            [
                'task_type' => ReputationTaskType::PRINT_REVIEW_QR_SIGN,
                'status' => ReputationTaskStatus::COMPLETED,
                'title' => 'Print front desk QR sign',
                'description' => 'Print and place the review request QR sign at the front desk.',
                'due_at' => now()->subDay(),
                'completed_at' => now()->subHours(6),
                'source_key' => 'demo:print-qr-sign:'.$location->id,
            ],
        ];

        foreach ($taskData as $task) {
            ReputationTask::query()->updateOrCreate([
                'tenant_id' => $location->tenant_id,
                'location_id' => $location->id,
                'source_key' => $task['source_key'],
            ], array_merge($task, [
                'assigned_to_user_id' => $user->id,
                'source' => 'system',
                'metadata' => [
                    'source' => 'greplio-demo-seeder',
                    'review_count' => count($reviews),
                ],
            ]));
        }
    }

    private function reviewRequestCampaignDemo(Location $location, User $user): void
    {
        $emailTemplate = ReviewRequestTemplate::query()->updateOrCreate([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'channel' => ReviewRequestChannel::EMAIL,
            'name' => 'Safe honest feedback email',
        ], [
            'subject' => 'How was your visit to {{Location Name}}?',
            'body' => ReviewRequestTemplate::SAFE_DEFAULT_BODY,
            'status' => ReviewRequestTemplateStatus::ACTIVE,
            'is_default' => true,
            'metadata' => [
                'source' => 'greplio-demo-seeder',
            ],
        ]);

        ReviewRequestTemplate::query()->updateOrCreate([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'channel' => ReviewRequestChannel::SMS,
            'name' => 'Safe honest feedback SMS',
        ], [
            'subject' => null,
            'body' => ReviewRequestTemplate::SAFE_DEFAULT_BODY,
            'status' => ReviewRequestTemplateStatus::ACTIVE,
            'is_default' => true,
            'metadata' => [
                'source' => 'greplio-demo-seeder',
            ],
        ]);

        $asset = $location->reviewRequestAssets()->where('is_default', true)->first();
        $campaign = ReviewRequestCampaign::query()->updateOrCreate([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'name' => 'Demo review request draft',
        ], [
            'review_request_template_id' => $emailTemplate->id,
            'review_request_asset_id' => $asset?->id,
            'channel' => ReviewRequestChannel::EMAIL,
            'status' => ReviewRequestCampaignStatus::DRAFT,
            'subject' => $emailTemplate->subject,
            'message_body' => $emailTemplate->body,
            'review_url' => $asset?->review_link ?: $location->google_maps_url,
            'review_url_source' => $asset === null ? 'location' : 'asset',
            'created_by_user_id' => $user->id,
            'metadata' => [
                'source' => 'greplio-demo-seeder',
            ],
        ]);

        foreach ([
            ['Ana', 'Example', 'ana@example.com', '+15555550101', true, true, ReviewRequestChannelPreference::BOTH],
            ['Mark', 'Example', 'mark@example.com', null, true, false, ReviewRequestChannelPreference::EMAIL],
            ['Sara', 'Example', null, '+15555550102', false, true, ReviewRequestChannelPreference::SMS],
        ] as $recipientData) {
            ReviewRequestRecipient::query()->updateOrCreate([
                'tenant_id' => $location->tenant_id,
                'location_id' => $location->id,
                'email' => $recipientData[2],
                'phone_normalized' => $recipientData[3],
            ], [
                'first_name' => $recipientData[0],
                'last_name' => $recipientData[1],
                'phone' => $recipientData[3],
                'channel_preference' => $recipientData[6],
                'email_consent' => $recipientData[4],
                'sms_consent' => $recipientData[5],
                'source' => ReviewRequestRecipientSource::DEMO,
                'metadata' => [
                    'source' => 'greplio-demo-seeder',
                    'campaign_id' => $campaign->id,
                ],
            ]);
        }
    }
}
