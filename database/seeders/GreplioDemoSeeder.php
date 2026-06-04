<?php

namespace Database\Seeders;

use App\Constants\BrandVoiceResponseLength;
use App\Constants\BrandVoiceTone;
use App\Constants\IndustryBusinessType;
use App\Constants\ReputationTaskStatus;
use App\Constants\ReputationTaskType;
use App\Constants\ReviewReplyDraftStatus;
use App\Constants\ReviewRequestAssetStatus;
use App\Constants\ReviewRequestAssetType;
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
use App\Models\ReviewRiskAlert;
use App\Models\ReviewSyncRun;
use App\Models\Tenant;
use App\Models\User;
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
        ];
    }

    /**
     * @return array<int, array<string, string>>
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
            ],
            [
                'name' => 'Northstar Dental Studio',
                'city' => 'Denver',
                'state' => 'CO',
                'region' => 'Mountain',
                'address' => '48 Sample Pine St',
            ],
            [
                'name' => 'Elm & Ivy Spa',
                'city' => 'Portland',
                'state' => 'OR',
                'region' => 'West',
                'address' => '810 Fictional Market Rd',
            ],
            [
                'name' => 'Summit Local Fitness',
                'city' => 'Charlotte',
                'state' => 'NC',
                'region' => 'Southeast',
                'address' => '33 Example Station Blvd',
            ],
        ];
    }

    /**
     * @param  array<string, string>  $data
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
            'city' => $data['city'],
            'state' => $data['state'],
            'postal_code' => '1000'.$index,
            'country' => 'US',
            'timezone' => 'America/New_York',
            'region' => $data['region'],
            'status' => 'active',
        ]);
    }

    private function externalIdentity(Location $location, int $index): ExternalLocationIdentity
    {
        return ExternalLocationIdentity::query()->updateOrCreate([
            'location_id' => $location->id,
            'provider_slug' => 'google',
            'provider_location_id' => 'demo-google-location-'.$index,
        ], [
            'tenant_id' => $location->tenant_id,
            'external_id_type' => 'place_id',
            'external_id_value' => 'ChIJDemoGreplioPlace'.str_pad((string) $index, 2, '0', STR_PAD_LEFT),
            'place_id' => 'ChIJDemoGreplioPlace'.str_pad((string) $index, 2, '0', STR_PAD_LEFT),
            'cid' => '10000000000000000'.$index,
            'maps_url' => 'https://maps.example.test/greplio-demo-'.$index,
            'profile_url' => 'https://business.example.test/greplio-demo-'.$index,
            'metadata' => [
                'source' => 'greplio-demo-seeder',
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
}
