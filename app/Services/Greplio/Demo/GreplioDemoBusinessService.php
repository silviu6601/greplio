<?php

namespace App\Services\Greplio\Demo;

use App\Constants\AlertNotificationChannel;
use App\Constants\AlertNotificationDeliveryStatus;
use App\Constants\GreplioAlertSeverity;
use App\Constants\GreplioAlertStatus;
use App\Constants\GreplioAlertType;
use App\Constants\GreplioGoLiveState;
use App\Constants\GreplioOperationsActionType;
use App\Constants\LocationStatus;
use App\Constants\ReportLocationScope;
use App\Constants\ReportPeriodType;
use App\Constants\ReputationTaskStatus;
use App\Constants\ReputationTaskType;
use App\Constants\ReviewReplyDraftStatus;
use App\Constants\ReviewSentiment;
use App\Constants\ReviewSyncStatus;
use App\Constants\TenancyPermissionConstants;
use App\Dto\LocalVisibilityOrigin;
use App\Models\AlertNotificationDelivery;
use App\Models\BusinessIssue;
use App\Models\BusinessProfileSnapshot;
use App\Models\GreplioAlert;
use App\Models\Location;
use App\Models\LocationSeoSnapshot;
use App\Models\LocationSeoSuggestion;
use App\Models\LocationVisibilityResult;
use App\Models\LocationVisibilitySnapshot;
use App\Models\LocationVisibilityTerm;
use App\Models\Permission;
use App\Models\ReputationTask;
use App\Models\Review;
use App\Models\ReviewAnalysisResult;
use App\Models\ReviewReplyDraft;
use App\Models\ReviewSyncRun;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\User;
use App\Models\WeeklyReport;
use App\Services\Greplio\CustomerSuccess\GreplioCustomerSummaryService;
use App\Services\Greplio\CustomerSuccess\GreplioMonthlyValueReviewService;
use App\Services\Greplio\Operations\GreplioOperationsActionService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Step 21A — first-class sales demo workspace.
 *
 * Each requesting user gets their OWN isolated demo tenant persisted with
 * real product models so the real Greplio pages can render them. Every row is
 * clearly synthetic (tenant is_demo = true, "- Demo" location names, review
 * ids prefixed greplio-demo-). Provisioning is deterministic and idempotent,
 * performs zero provider calls and never touches the user's real tenants.
 *
 * Step 21A.1 — sales demo depth: the same provisioning also persists sample
 * Local Visibility observations, Profile Health snapshots, a durable
 * Issue -> Action -> Outcome chain, and in-app-only notification history so
 * the real Local Visibility and Outcome surfaces never render empty in the
 * demo workspace.
 */
final class GreplioDemoBusinessService
{
    /**
     * @return array<string, mixed>
     */
    public function provisionForUser(User $user): array
    {
        return DB::transaction(function () use ($user): array {
            $tenant = $this->demoTenantFor($user);
            if ($tenant === null) {
                $tenant = $this->createDemoTenant($user);
                $this->attachOwner($tenant, $user);
            }

            $this->seedPortfolio($tenant, $user);

            return [
                'created' => false,
                'tenant_id' => (int) $tenant->id,
                'tenant_uuid' => (string) $tenant->uuid,
                'tenant_name' => (string) $tenant->name,
                'locations' => Location::query()->where('tenant_id', $tenant->id)->count(),
                'reviews' => Review::query()->where('tenant_id', $tenant->id)->count(),
                'is_demo' => true,
            ];
        });
    }

    public function demoTenantFor(User $user): ?Tenant
    {
        return Tenant::query()
            ->where('is_demo', true)
            ->where('domain', 'greplio-demo-'.$user->id)
            ->first();
    }

    public function createDemoTenant(User $user): Tenant
    {
        return Tenant::query()->create([
            'name' => 'Sample Business (Demo)',
            'uuid' => (string) Str::uuid(),
            'domain' => 'greplio-demo-'.$user->id,
            'is_demo' => true,
            'is_name_auto_generated' => false,
            'created_by' => $user->id,
        ]);
    }

    private function attachOwner(Tenant $tenant, User $user): void
    {
        if (! $tenant->users()->whereKey($user->id)->exists()) {
            $tenant->users()->attach($user);
        }
        /** @var TenantUser|null $tenantUser */
        $tenantUser = $user->tenants()->where('tenant_id', $tenant->id)->first()?->pivot;
        if ($tenantUser === null) {
            return;
        }
        foreach ($this->ownerPermissions() as $permission) {
            Permission::findOrCreate($permission, 'web');
            $tenantUser->givePermissionTo($permission);
        }
    }

    /**
     * @return array<int, string>
     */
    private function ownerPermissions(): array
    {
        return [
            TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_CREATE_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_UPDATE_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEWS,
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEW_REQUESTS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_REQUESTS,
            TenancyPermissionConstants::PERMISSION_SEND_REVIEW_REQUESTS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_REQUEST_SETTINGS,
            TenancyPermissionConstants::PERMISSION_INVITE_MEMBERS,
            TenancyPermissionConstants::PERMISSION_MANAGE_TEAM,
        ];
    }

    private function seedPortfolio(Tenant $tenant, ?User $user): void
    {
        $portfolio = [
            [
                'name' => 'Fern & Ember Bistro — Demo',
                'category' => 'Restaurant',
                'city' => 'Austin',
                'state' => 'TX',
                'region' => 'Central',
                'rating' => 4.6,
                'review_count' => 142,
                'story' => 'critical_unanswered_review',
                'phone' => '+1 512-555-0110',
                'website' => 'https://www.fern-and-ember.example',
            ],
            [
                'name' => 'Cedarline Dental Studio — Demo',
                'category' => 'Dental Clinic',
                'city' => 'Denver',
                'state' => 'CO',
                'region' => 'Mountain',
                'rating' => 4.3,
                'review_count' => 87,
                'story' => 'profile_and_cadence_gap',
                'phone' => null,
                'website' => null,
            ],
            [
                'name' => 'Golden Harbor Taproom — Demo',
                'category' => 'Bar',
                'city' => 'Portland',
                'state' => 'OR',
                'region' => 'West',
                'rating' => 4.4,
                'review_count' => 118,
                'story' => 'prepared_post',
                'phone' => '+1 503-555-0145',
                'website' => 'https://www.golden-harbor.example',
            ],
            [
                'name' => 'Aster Lane Pet Clinic — Demo',
                'category' => 'Veterinary care',
                'city' => 'Austin',
                'state' => 'TX',
                'region' => 'Central',
                'rating' => 4.9,
                'review_count' => 231,
                'story' => 'strong_performer',
                'phone' => '+1 512-555-0177',
                'website' => 'https://www.aster-lane.example',
            ],
        ];

        /** @var array<string, Location> $storyLocations */
        $storyLocations = [];

        foreach ($portfolio as $index => $data) {
            $location = $this->location($tenant, $data, $index);
            $storyLocations[(string) $data['story']] = $location;
            $this->snapshot($location, $data);
            $this->reviews($location, $data, $index);
            $this->syncRun($location);
            $this->seoSnapshot($location, $data);
            $this->visibility($location, $data);
            if ($data['story'] === 'prepared_post') {
                $this->preparedPost($location);
            }
            $this->outcomeHistory($location, (string) $data['story']);
        }

        if ($user !== null) {
            $this->demoNotifications(
                $tenant,
                $user,
                $storyLocations['critical_unanswered_review'] ?? null,
                $storyLocations['profile_and_cadence_gap'] ?? null,
            );
            $this->demoCustomerSuccessSummaries($tenant, $user);
        }
    }

    /**
     * Step 22A — clearly labeled SAMPLE weekly brief + first-month summary for
     * the demo workspace. The weekly row is generated through the real
     * summary service from the persisted demo facts (notify disabled); the
     * first-month row is a hand-curated SAMPLE mirroring the demo story so the
     * real summary surface never looks empty and can never be mistaken for a
     * real client month. Zero external writes/notifications.
     */
    private function demoCustomerSuccessSummaries(Tenant $tenant, User $user): void
    {
        if (! (bool) $tenant->is_demo) {
            return;
        }

        $now = now();
        $tenant->update([
            'go_live_state' => GreplioGoLiveState::LIVE,
            'go_live_at' => $now->copy()->subDays(31)->setTime(9, 0),
            'activation_completed_at' => $now->copy()->subDays(31)->setTime(9, 0),
        ]);

        $summaries = app(GreplioCustomerSummaryService::class);
        $summaries->generateWeeklyBrief($tenant, $user, now: CarbonImmutable::instance($now), notify: false);

        $monthStart = Carbon::instance($now)->subDays(31)->setTime(9, 0);
        $monthEnd = Carbon::instance($now)->subDays(1)->endOfDay();
        $facts = [
            'period_start' => $monthStart->toDateString(),
            'period_end' => $monthEnd->toDateString(),
            'window' => 'DAY_15_30',
            'first_month' => true,
            'sample_data' => true,
            'location_count' => 4,
            'single_location' => false,
            'generated_at' => $now->toDateTimeString(),
            'changes' => [
                'new_reviews' => 19,
                'important_new_reviews' => 1,
                'unanswered_new_reviews' => 1,
            ],
            'prepared' => [
                'reply_drafts' => 1,
                'replies_completed' => 0,
                'google_post_drafts' => 1,
                'google_posts_published' => 0,
                'issues_found' => 2,
                'issues_resolved' => 1,
                'tasks_created' => 2,
                'tasks_completed' => 1,
            ],
            'open_state' => [
                'issues_open' => 1,
                'tasks_open' => 1,
            ],
            'outcomes' => [
                'resolved_stable' => 1,
                'improving' => 1,
                'no_measurable_change' => 0,
                'causality' => 'not_claimed',
            ],
            'needs_you' => [
                'priority_action' => 'review_reply',
                'priority_title' => 'Approve the reply to a critical review',
                'secondary_count' => 2,
            ],
            'business_health' => [
                'status' => 'needs_attention',
                'attention_locations' => 1,
                'profile_health_issues' => 2,
            ],
            'operational_health' => [
                'attention_count' => 0,
                'items' => [],
            ],
            'visibility' => [
                'observations' => 19,
                'measured' => true,
            ],
            'sections' => ['outcomes', 'visibility'],
        ];

        $fingerprint = $summaries->fingerprint($facts);
        $text = 'Sample data: First month with Greplio — this is a synthetic sample summary. '
            .'Found 19 sample reviews (1 critical). Prepared 1 reply draft, 1 Google Post draft, and 2 actions. '
            .'1 issue resolved and stable after action (observed, not claimed as caused). '
            .'Needs you: approve the reply to a critical review.';

        WeeklyReport::query()->updateOrCreate([
            'tenant_id' => $tenant->id,
            'period_type' => ReportPeriodType::FIRST_MONTH,
            'period_start' => $monthStart->toDateString(),
            'period_end' => $monthEnd->toDateString(),
            'location_scope_key' => ReportLocationScope::ALL,
        ], [
            'location_scope' => ReportLocationScope::ALL,
            'location_ids' => null,
            'summary_text' => $text,
            'metrics' => $facts,
            'facts' => $facts,
            'recommended_actions' => [
                ['title' => 'Approve the reply to a critical review', 'kind' => 'needs_you'],
                ['title' => 'Nothing else needs you right now', 'kind' => 'monitor'],
            ],
            'generated_at' => $now,
            'material_fingerprint' => $fingerprint,
            'lifecycle_window' => 'DAY_15_30',
            'status' => 'current',
            'ai_used' => false,
            'ai_model' => null,
        ]);

        $this->demoMonthlyValueReview($tenant, $summaries, $now);
    }

    /**
     * Step 23A — clearly labeled SAMPLE Monthly Greplio Value Review for the
     * demo workspace. Hand-curated from the same synthetic demo story so the
     * real monthly review surface never looks empty; zero notifications and
     * zero external writes.
     */
    private function demoMonthlyValueReview(Tenant $tenant, GreplioCustomerSummaryService $summaries, \DateTimeInterface $now): void
    {
        $reference = CarbonImmutable::instance($now)->subMonthNoOverflow()->startOfMonth();
        $periodStart = $reference->startOfMonth()->startOfDay();
        $periodEnd = $reference->endOfMonth()->endOfDay();
        $periodDays = (int) $periodStart->diffInDays($periodEnd) + 1;

        $facts = [
            'period_type' => ReportPeriodType::MONTHLY_VALUE_REVIEW,
            'period_start' => $periodStart->toDateString(),
            'period_end' => $periodEnd->toDateString(),
            'period_label' => $periodStart->format('F Y'),
            'timezone' => 'UTC',
            'generated_at' => CarbonImmutable::instance($now)->toDateTimeString(),
            'sample_data' => true,
            'location_count' => 4,
            'single_location' => false,
            'monitoring' => [
                'period_days' => $periodDays,
                'locations_expected' => 4,
                'locations_monitored' => 4,
                'review_sync_days' => $periodDays,
                'profile_sync_days' => $periodDays,
                'covered_days' => $periodDays,
                'interruption_days' => 0,
                'interrupted' => false,
                'failed_sync_runs' => 0,
                'last_successful_sync_at' => null,
                'connection_state' => 'ok',
                'connection_label' => 'Google connection healthy',
                'connection_detail' => null,
                'connection_action' => null,
            ],
            'reputation' => [
                'owner_metrics' => [
                    'available' => true,
                    'locations_with_metrics' => 4,
                    'rating_start' => 4.6,
                    'rating_end' => 4.7,
                    'review_count_start' => 318,
                    'review_count_end' => 337,
                ],
                'new_reviews' => 19,
                'important_reviews' => 1,
                'awaiting_reply' => 1,
                'replies_prepared' => 1,
                'replies_approved' => 0,
            ],
            'profile_health' => [
                'issues_found' => 1,
                'issues_resolved' => 1,
                'issues_open' => 0,
                'current_issue' => null,
            ],
            'google_posts' => [
                'prepared' => 1,
                'approved' => 0,
                'published' => 0,
                'failed' => 0,
                'cancelled' => 0,
            ],
            'issues_tasks' => [
                'issues_found' => 2,
                'issues_resolved' => 1,
                'issues_open' => 1,
                'tasks_created' => 2,
                'tasks_completed' => 1,
                'tasks_open' => 1,
            ],
            'outcomes' => [
                'horizon' => '30d',
                'resolved_stable' => 1,
                'improving' => 1,
                'no_measurable_change' => 0,
                'worsening' => 0,
                'follow_up_due' => 0,
                'causality' => 'not_claimed',
            ],
            'local_visibility' => [
                'observations' => 19,
                'locations_covered' => 4,
                'gaps_observed' => 2,
                'measured' => true,
            ],
            'needs_you' => [
                'priority_title' => 'Approve the reply to a critical review',
                'priority_summary' => 'A critical review for the downtown location still needs a reply.',
                'priority_link' => 'reviews',
                'priority_needs_human' => true,
                'secondary_count' => 1,
                'secondary' => [
                    ['type' => 'approve_campaign', 'title' => 'Approve review growth campaign', 'detail' => 'Sample location'],
                ],
            ],
            'business_health' => [
                'status' => 'needs_attention',
                'attention_locations' => 1,
                'profile_health_issues' => 1,
            ],
            'operational_health' => [
                'attention_count' => 0,
                'critical_count' => 0,
                'interrupted' => false,
                'items' => [
                    ['type' => 'google_connection', 'state' => 'ok', 'label' => 'Google connection healthy', 'detail' => 'Sample data — monitoring is running normally.'],
                ],
            ],
            'next_month' => [
                'priority_title' => 'Approve the reply to a critical review',
                'priority_summary' => 'A critical review for the downtown location still needs a reply.',
                'priority_link' => 'reviews',
                'supporting' => [
                    ['title' => 'Review the prepared Google post', 'link' => 'google_posts'],
                ],
            ],
            'sections' => ['monitoring', 'reputation', 'profile_health', 'google_posts', 'issues_tasks', 'outcomes', 'local_visibility'],
        ];

        $facts['executive_summary'] = [
            'found' => ['1 important review found', '1 profile issue found'],
            'prepared' => ['1 reply draft prepared', '1 Google Post draft prepared', '2 actions prepared'],
            'completed' => ['1 profile issue resolved', '1 action completed'],
            'outcomes' => ['1 issue resolved and stable after action (observed, not claimed as caused)'],
            'needs_attention' => ['Approve the reply to a critical review'],
            'next' => ['Approve the reply to a critical review'],
        ];

        $facts['summary_text'] = 'Sample data: Monthly Greplio value review — '.$periodStart->format('F Y')
            .' ('.$periodStart->toDateString().' to '.$periodEnd->toDateString().').'
            ."\n".'Monitoring coverage: confirmed monitoring on '.$periodDays.' of '.$periodDays.' day(s).'
            ."\n".'What Greplio found: 1 important review found; 1 profile issue found.'
            ."\n".'What Greplio prepared: 1 reply draft prepared; 1 Google Post draft prepared; 2 actions prepared.'
            ."\n".'Your team completed: 1 profile issue resolved; 1 action completed.'
            ."\n".'Observed: 1 issue resolved and stable after action (observed, not claimed as caused).'
            ."\n".'Needs attention: Approve the reply to a critical review.'
            ."\n".'Next month: Approve the reply to a critical review.';

        WeeklyReport::query()->updateOrCreate([
            'tenant_id' => $tenant->id,
            'period_type' => ReportPeriodType::MONTHLY_VALUE_REVIEW,
            'period_start' => $periodStart->toDateString(),
            'period_end' => $periodEnd->toDateString(),
            'location_scope_key' => ReportLocationScope::ALL,
        ], [
            'location_scope' => ReportLocationScope::ALL,
            'location_ids' => null,
            'summary_text' => (string) $facts['summary_text'],
            'metrics' => $facts,
            'facts' => $facts,
            'recommended_actions' => [
                ['title' => 'Approve the reply to a critical review', 'kind' => 'next_month', 'url' => 'reviews'],
            ],
            'generated_at' => CarbonImmutable::instance($now),
            'material_fingerprint' => app(GreplioMonthlyValueReviewService::class)->fingerprint($facts),
            'lifecycle_window' => null,
            'status' => 'current',
            'ai_used' => false,
            'ai_model' => null,
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function location(Tenant $tenant, array $data, int $index): Location
    {
        $name = (string) $data['name'];
        $slug = 'greplio-demo-'.Str::slug($name).'-'.$index;

        return Location::query()->updateOrCreate([
            'tenant_id' => $tenant->id,
            'slug' => $slug,
        ], [
            'uuid' => (string) Str::uuid(),
            'name' => $name,
            'city' => (string) $data['city'],
            'state' => (string) $data['state'],
            'region' => (string) $data['region'],
            'country' => 'US',
            'phone' => $data['phone'],
            'website_url' => $data['website'],
            'timezone' => $data['state'] === 'TX' ? 'America/Chicago' : 'America/Denver',
            'status' => LocationStatus::ACTIVE,
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function snapshot(Location $location, array $data): void
    {
        BusinessProfileSnapshot::query()->updateOrCreate([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'provider_slug' => 'google-business-profile',
        ], [
            'business_name' => $location->name,
            'rating' => (float) $data['rating'],
            'review_count' => (int) $data['review_count'],
            'rating_distribution' => [
                5 => (int) round(((float) $data['rating'] - 3.5) * 40),
                4 => 30,
                3 => 8,
                2 => 4,
                1 => 2,
            ],
            'primary_category' => (string) $data['category'],
            'phone' => $data['phone'],
            'website' => $data['website'],
            'address' => $location->city.', '.$location->state,
            'work_hours' => ['monday' => '09:00-18:00'],
            'description' => 'Synthetic sample profile for the Greplio demo workspace.',
            'total_photos' => 12,
            'is_claimed' => true,
            'latitude' => 30.3,
            'longitude' => -97.7,
            'raw_payload' => ['source' => 'greplio_demo_synthetic'],
            'synced_at' => now()->subHours(2),
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function reviews(Location $location, array $data, int $locationIndex): void
    {
        $patterns = [
            'critical_unanswered_review' => [1, 5, 4, 5],
            'profile_and_cadence_gap' => [4, 3, 4, 5],
            'prepared_post' => [5, 4, 5, 4],
            'strong_performer' => [5, 5, 5, 4, 5],
        ];
        $ratings = $patterns[$data['story']] ?? [4, 5];

        foreach ($ratings as $reviewIndex => $rating) {
            $isCritical = $data['story'] === 'critical_unanswered_review' && $reviewIndex === 0 && (int) $rating <= 2;
            $externalId = 'greplio-demo-'.Str::slug((string) $location->name).'-'.$reviewIndex;
            $review = Review::query()->updateOrCreate([
                'tenant_id' => $location->tenant_id,
                'external_review_id' => $externalId,
            ], [
                'location_id' => $location->id,
                'provider_slug' => 'google-business-profile',
                'review_url' => null,
                'reviewer_name' => 'Sample reviewer '.($locationIndex + 1).'-'.($reviewIndex + 1),
                'rating' => $rating,
                'rating_max' => 5,
                'review_text' => $this->reviewCopy($data['story'], (int) $rating, (int) $reviewIndex),
                'original_language' => 'en',
                'reviewed_at' => $this->reviewedAt($data['story'], (int) $reviewIndex),
                'is_answered' => $isCritical ? false : true,
                'owner_replied_at' => $isCritical ? null : $this->reviewedAt($data['story'], (int) $reviewIndex)->addDays(2),
                'has_owner_answer' => ! $isCritical,
                'sentiment' => (int) $rating >= 4 ? ReviewSentiment::POSITIVE : ((int) $rating === 3 ? ReviewSentiment::NEUTRAL : ReviewSentiment::NEGATIVE),
                'is_risky' => $isCritical,
                'risk_score' => $isCritical ? 9 : null,
                'synced_at' => now()->subHours(1),
                'raw_payload' => ['source' => 'greplio_demo_synthetic'],
            ]);

            if ($isCritical) {
                $this->replyDraft($review);
                $this->reviewAnalysis($review, ['wait_time', 'service'], 'high');
            }
        }

        if ($data['story'] === 'strong_performer') {
            $this->historicalResolvedIssueReviews($location, $locationIndex);
        }
    }

    private function syncRun(Location $location): void
    {
        ReviewSyncRun::query()->updateOrCreate([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'provider_slug' => 'google-business-profile',
            'status' => ReviewSyncStatus::COMPLETED,
        ], [
            'started_at' => now()->subHours(3),
            'finished_at' => now()->subHours(2),
            'reviews_found' => 5,
            'new_reviews_count' => 5,
            'metadata' => ['source' => 'greplio_demo_synthetic'],
        ]);
    }

    private function replyDraft(Review $review): void
    {
        ReviewReplyDraft::query()->updateOrCreate([
            'tenant_id' => $review->tenant_id,
            'review_id' => $review->id,
            'source' => 'greplio_demo_synthetic',
        ], [
            'location_id' => $review->location_id,
            'status' => ReviewReplyDraftStatus::PENDING_REVIEW,
            'draft_text' => 'Sample draft reply — a human would review and approve this before anything is published. This workspace contains sample data only.',
            'review_language_code' => 'en',
            'generator_slug' => 'rule_based_v1',
            'tone' => 'appreciative',
            'language' => 'en',
            'risk_level' => 'high',
            'sentiment' => 'negative',
            'requires_approval' => true,
            'metadata' => ['demo' => true, 'source' => 'greplio_demo_synthetic'],
        ]);
    }

    private function preparedPost(Location $location): void
    {
        LocationSeoSuggestion::query()->updateOrCreate([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'suggestion_type' => 'google_post',
            'title' => 'Prepared sample post for Golden Harbor Taproom — Demo',
        ], [
            'priority' => 'high',
            'status' => 'suggested',
            'publish_status' => 'draft',
            'scheduled_for' => now()->addDays(3),
            'summary' => 'Synthetic sample Google post prepared for the demo workspace.',
            'suggested_post_text' => 'Sample post — Golden Harbor Taproom Demo keeps its taps seasonal. Check current details before you visit. This is sample data.',
            'reason' => 'greplio demo synthetic evidence',
            'metadata' => ['demo' => true, 'content_family' => 'VISIT_PLANNING'],
        ]);
    }

    private function reviewCopy(string $story, int $rating, int $reviewIndex): string
    {
        if ($story === 'critical_unanswered_review' && $rating <= 2) {
            return 'Synthetic sample review: we waited much longer than expected and no one explained the delay. Sample data for the Greplio demo only.';
        }
        if ($story === 'strong_performer' && $reviewIndex >= 5 && $rating <= 2) {
            return 'Synthetic sample review (older history): the appointment ran well over the scheduled time and communication was unclear. Sample data for the Greplio demo only.';
        }
        if ($rating >= 5) {
            return 'Synthetic sample review: welcoming team and a great experience from start to finish.';
        }
        if ($rating === 4) {
            return 'Synthetic sample review: really good experience — would come back again.';
        }
        if ($story === 'strong_performer' && $reviewIndex >= 5) {
            return 'Synthetic sample review (older history): the wait for our appointment was much longer than expected. Sample data for the Greplio demo only.';
        }

        return 'Synthetic sample review: decent overall, but the wait was longer than expected.';
    }

    private function reviewedAt(string $story, int $reviewIndex): Carbon
    {
        $days = match ($story) {
            'critical_unanswered_review' => [1, 13, 36, 60],
            'profile_and_cadence_gap' => [2, 16, 41, 68],
            'prepared_post' => [3, 18, 44, 73],
            'strong_performer' => [1, 24, 32, 55, 78],
            default => [$reviewIndex * 9 + 1],
        };

        return now()->subDays(max(0, (int) ($days[$reviewIndex] ?? ($reviewIndex * 9 + 1))))->setTime(12, 0);
    }

    private function historicalResolvedIssueReviews(Location $location, int $locationIndex): void
    {
        foreach ([
            ['external' => '-5', 'rating' => 2, 'days' => 92],
            ['external' => '-6', 'rating' => 3, 'days' => 84],
        ] as $historical) {
            $externalId = 'greplio-demo-'.Str::slug((string) $location->name).$historical['external'];
            $reviewedAt = now()->subDays((int) $historical['days'])->setTime(12, 0);
            $review = Review::query()->updateOrCreate([
                'tenant_id' => $location->tenant_id,
                'external_review_id' => $externalId,
            ], [
                'location_id' => $location->id,
                'provider_slug' => 'google-business-profile',
                'review_url' => null,
                'reviewer_name' => 'Sample reviewer '.($locationIndex + 1).'-5',
                'rating' => (int) $historical['rating'],
                'rating_max' => 5,
                'review_text' => $this->reviewCopy('strong_performer', (int) $historical['rating'], 6),
                'original_language' => 'en',
                'reviewed_at' => $reviewedAt,
                'is_answered' => true,
                'owner_replied_at' => $reviewedAt->copy()->addDays(3),
                'has_owner_answer' => true,
                'sentiment' => (int) $historical['rating'] <= 2 ? ReviewSentiment::NEGATIVE : ReviewSentiment::NEUTRAL,
                'is_risky' => false,
                'risk_score' => null,
                'synced_at' => now()->subHours(1),
                'raw_payload' => ['source' => 'greplio_demo_synthetic'],
            ]);

            $this->reviewAnalysis($review, ['wait_time'], 'high');
        }
    }

    /**
     * @param  array<int, string>  $categories
     */
    private function reviewAnalysis(Review $review, array $categories, string $riskLevel): void
    {
        ReviewAnalysisResult::query()->updateOrCreate([
            'tenant_id' => $review->tenant_id,
            'review_id' => $review->id,
            'analysis_version' => 'v1',
        ], [
            'location_id' => $review->location_id,
            'sentiment' => 'negative',
            'risk_score' => 8,
            'risk_level' => $riskLevel,
            'reply_needed' => true,
            'detected_language' => 'en',
            'topics' => $categories,
            'complaint_categories' => $categories,
            'praise_categories' => [],
            'review_highlights' => [],
            'recommended_action' => 'reply_and_investigate',
            'summary' => 'Synthetic sample review analysis for the Greplio demo workspace.',
            'analyzed_at' => $review->reviewed_at !== null ? Carbon::parse($review->reviewed_at)->addHour() : now(),
        ]);
    }

    /**
     * Profile Health reads persisted LocationSeoSnapshot rows. Demo rows make
     * the real Google Profile Health page useful: one location with concrete
     * missing fields, one with a posting-cadence gap, and healthy/complete
     * profiles for comparison.
     *
     * @param  array<string, mixed>  $data
     */
    private function seoSnapshot(Location $location, array $data): void
    {
        $state = match ($data['story']) {
            'critical_unanswered_review' => [
                'posts_count' => 1,
                'latest_post_at' => now()->subDays(60),
                'main_image_present' => true,
                'logo_present' => true,
                'total_photos' => 18,
                'profile_completeness_score' => 82,
                'missing_profile_fields' => [],
            ],
            'profile_and_cadence_gap' => [
                'posts_count' => 0,
                'latest_post_at' => null,
                'main_image_present' => true,
                'logo_present' => false,
                'total_photos' => 4,
                'profile_completeness_score' => 42,
                'missing_profile_fields' => ['phone', 'website'],
            ],
            'prepared_post' => [
                'posts_count' => 1,
                'latest_post_at' => now()->subDays(72),
                'main_image_present' => true,
                'logo_present' => true,
                'total_photos' => 15,
                'profile_completeness_score' => 88,
                'missing_profile_fields' => [],
            ],
            default => [
                'posts_count' => 4,
                'latest_post_at' => now()->subDays(6),
                'main_image_present' => true,
                'logo_present' => true,
                'total_photos' => 32,
                'profile_completeness_score' => 100,
                'missing_profile_fields' => [],
            ],
        };

        $seo = LocationSeoSnapshot::query()->updateOrCreate([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'source' => 'greplio_demo_synthetic',
        ], array_merge($state, [
            'business_profile_snapshot_id' => BusinessProfileSnapshot::query()
                ->where('tenant_id', $location->tenant_id)
                ->where('location_id', $location->id)
                ->latest('synced_at')
                ->value('id'),
            'rating' => (float) $data['rating'],
            'review_count' => (int) $data['review_count'],
            'categories' => [(string) $data['category']],
            'days_since_latest_post' => null,
            'synced_at' => now()->subHours(2),
            'metadata' => ['source' => 'greplio_demo_synthetic'],
        ]));

        $seo->forceFill([
            'days_since_latest_post' => ($state['latest_post_at'] ?? null) !== null
                ? (int) max(0, round($state['latest_post_at']->diffInDays(now(), false)))
                : null,
        ])->save();
    }

    /**
     * Local Visibility sample state: grounded tracked terms, near-premises +
     * market-reference snapshots, and normalized result evidence. This makes
     * the real Local Visibility page (and its deterministic manager layer)
     * render non-empty, with one clear opportunity, a strong comparison
     * location, and honest profile/cadence context.
     *
     * @param  array<string, mixed>  $data
     */
    private function visibility(Location $location, array $data): void
    {
        foreach ($this->visibilityPlan((string) $data['story']) as $termData) {
            $term = LocationVisibilityTerm::query()->updateOrCreate([
                'tenant_id' => $location->tenant_id,
                'location_id' => $location->id,
                'term' => (string) $termData['term'],
            ], [
                'source_type' => (string) $termData['source_type'],
                'source_id' => $termData['source_id'] ?? null,
                'is_active' => true,
                'metadata' => [
                    'intent_class' => $termData['intent_class'],
                    'provenance' => $termData['provenance'],
                    'source' => 'greplio_demo_synthetic',
                ],
            ]);

            [$lat, $lng] = $this->demoCoordinates((string) $location->city);
            $nearLabel = (new LocalVisibilityOrigin(
                role: LocalVisibilityOrigin::ROLE_NEAR_PREMISES,
                type: LocalVisibilityOrigin::TYPE_COORDINATE,
                latitude: $lat,
                longitude: $lng,
                zoom: '14z',
            ))->label();

            $this->upsertVisibilitySnapshot($location, $term, [
                'demo_key' => 'near-'.Str::slug((string) $termData['term']),
                'role' => LocalVisibilityOrigin::ROLE_NEAR_PREMISES,
                'type' => LocalVisibilityOrigin::TYPE_COORDINATE,
                'origin_label' => $nearLabel,
                'latitude' => $lat,
                'longitude' => $lng,
                'searched_at' => now()->subDays(2)->setTime(11, 0),
                'target_position' => $termData['near'],
            ], $termData['competitors']);

            $marketName = $this->marketName((string) $location->city);
            $marketLabel = (new LocalVisibilityOrigin(
                role: LocalVisibilityOrigin::ROLE_MARKET_REFERENCE,
                type: LocalVisibilityOrigin::TYPE_LOCATION_NAME,
                locationName: $marketName,
            ))->label();

            $this->upsertVisibilitySnapshot($location, $term, [
                'demo_key' => 'market-'.Str::slug((string) $termData['term']),
                'role' => LocalVisibilityOrigin::ROLE_MARKET_REFERENCE,
                'type' => LocalVisibilityOrigin::TYPE_LOCATION_NAME,
                'origin_label' => $marketLabel,
                'latitude' => null,
                'longitude' => null,
                'searched_at' => now()->subDays(2)->setTime(11, 30),
                'target_position' => $termData['market'],
            ], $termData['competitors']);

            if (($termData['previous_market'] ?? null) !== null && ($termData['market'] ?? null) !== null) {
                $this->upsertVisibilitySnapshot($location, $term, [
                    'demo_key' => 'market-prev-'.Str::slug((string) $termData['term']),
                    'role' => LocalVisibilityOrigin::ROLE_MARKET_REFERENCE,
                    'type' => LocalVisibilityOrigin::TYPE_LOCATION_NAME,
                    'origin_label' => $marketLabel,
                    'latitude' => null,
                    'longitude' => null,
                    'searched_at' => now()->subDays(35)->setTime(11, 0),
                    'target_position' => $termData['previous_market'],
                ], $termData['competitors']);
            }
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function visibilityPlan(string $story): array
    {
        return match ($story) {
            'critical_unanswered_review' => [
                [
                    'term' => 'bistro austin',
                    'intent_class' => 'generic_market',
                    'source_type' => LocationVisibilityTerm::SOURCE_GREPLIO_PRIMARY_CATEGORY,
                    'source_id' => null,
                    'provenance' => 'Sample term grounded in the demo primary Google category (Restaurant) and city (Austin).',
                    'near' => 2,
                    'market' => 28,
                    'previous_market' => 24,
                    'competitors' => 'austin',
                ],
                [
                    'term' => 'fern and ember austin',
                    'intent_class' => 'distinctive_name_overlap',
                    'source_type' => LocationVisibilityTerm::SOURCE_LOCATION_NAME,
                    'source_id' => null,
                    'provenance' => 'Sample branded search grounded in the demo location name and city.',
                    'near' => 1,
                    'market' => 1,
                    'competitors' => 'austin',
                ],
            ],
            'profile_and_cadence_gap' => [
                [
                    'term' => 'dentist denver',
                    'intent_class' => 'generic_market',
                    'source_type' => LocationVisibilityTerm::SOURCE_GREPLIO_PRIMARY_CATEGORY,
                    'source_id' => null,
                    'provenance' => 'Sample term grounded in the demo primary Google category (Dental Clinic) and city (Denver).',
                    'near' => 5,
                    'market' => null,
                    'competitors' => 'denver',
                ],
                [
                    'term' => 'dental clinic denver',
                    'intent_class' => 'generic_market',
                    'source_type' => LocationVisibilityTerm::SOURCE_GREPLIO_PRIMARY_CATEGORY,
                    'source_id' => null,
                    'provenance' => 'Sample term grounded in the demo profile category and city.',
                    'near' => 3,
                    'market' => 22,
                    'previous_market' => 19,
                    'competitors' => 'denver',
                ],
            ],
            'prepared_post' => [
                [
                    'term' => 'bar portland',
                    'intent_class' => 'generic_market',
                    'source_type' => LocationVisibilityTerm::SOURCE_GREPLIO_PRIMARY_CATEGORY,
                    'source_id' => null,
                    'provenance' => 'Sample term grounded in the demo primary Google category (Bar) and city (Portland).',
                    'near' => 1,
                    'market' => 7,
                    'previous_market' => 5,
                    'competitors' => 'portland',
                ],
                [
                    'term' => 'golden harbor portland',
                    'intent_class' => 'distinctive_name_overlap',
                    'source_type' => LocationVisibilityTerm::SOURCE_LOCATION_NAME,
                    'source_id' => null,
                    'provenance' => 'Sample branded search grounded in the demo location name and city.',
                    'near' => 1,
                    'market' => 2,
                    'competitors' => 'portland',
                ],
            ],
            'strong_performer' => [
                [
                    'term' => 'veterinarian austin',
                    'intent_class' => 'generic_market',
                    'source_type' => LocationVisibilityTerm::SOURCE_GREPLIO_PRIMARY_CATEGORY,
                    'source_id' => null,
                    'provenance' => 'Sample term grounded in the demo primary Google category (Veterinary care) and city (Austin).',
                    'near' => 1,
                    'market' => 2,
                    'competitors' => 'austin_vet',
                ],
                [
                    'term' => 'aster lane austin',
                    'intent_class' => 'distinctive_name_overlap',
                    'source_type' => LocationVisibilityTerm::SOURCE_LOCATION_NAME,
                    'source_id' => null,
                    'provenance' => 'Sample branded search grounded in the demo location name and city.',
                    'near' => 1,
                    'market' => 1,
                    'competitors' => 'austin_vet',
                ],
            ],
            default => [],
        };
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function upsertVisibilitySnapshot(
        Location $location,
        LocationVisibilityTerm $term,
        array $data,
        string $market,
    ): LocationVisibilitySnapshot {
        $key = $data['demo_key'];
        $existing = LocationVisibilitySnapshot::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->where('tracked_term_id', $term->id)
            ->where('metadata->demo_snapshot_key', $key)
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        $targetPosition = $data['target_position'];
        $snapshot = LocationVisibilitySnapshot::query()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'tracked_term_id' => $term->id,
            'searched_at' => $data['searched_at'],
            'search_origin_latitude' => $data['latitude'],
            'search_origin_longitude' => $data['longitude'],
            'search_origin_label' => $data['origin_label'],
            'provider' => 'dataforseo',
            'target_found' => $targetPosition !== null,
            'target_position' => $targetPosition,
            'result_count' => 0,
            'status' => LocationVisibilitySnapshot::STATUS_SUCCESS,
            'metadata' => [
                'source' => 'greplio_demo_synthetic',
                'demo_snapshot_key' => $key,
                'origin_role' => $data['role'],
                'origin_type' => $data['type'],
                'origin_label' => $data['origin_label'],
                'note' => 'Synthetic sample measurement for the Greplio demo workspace. No real provider request was made.',
            ],
        ]);

        $this->visibilityResults($snapshot, $location, $targetPosition, $market);

        return $snapshot;
    }

    private function visibilityResults(
        LocationVisibilitySnapshot $snapshot,
        Location $location,
        ?int $targetPosition,
        string $market,
    ): void {
        $entries = [];
        if ($targetPosition !== null) {
            $entries[$targetPosition] = [
                'business_name' => (string) $location->name,
                'place_id' => 'greplio-demo-place-'.$location->slug,
                'rating_value' => null,
                'votes_count' => null,
                'is_target' => true,
            ];
        }

        foreach ($this->competitorPool($market) as $index => $competitor) {
            $position = $targetPosition !== null && $index + 1 >= $targetPosition
                ? $index + 2
                : $index + 1;
            while (isset($entries[$position])) {
                $position++;
            }
            $entries[$position] = $competitor + ['is_target' => false];
        }

        ksort($entries);
        $count = 0;
        foreach ($entries as $position => $entry) {
            $count++;
            LocationVisibilityResult::query()->create([
                'snapshot_id' => $snapshot->id,
                'position' => $position,
                'business_name' => (string) $entry['business_name'],
                'place_id' => (string) $entry['place_id'],
                'address' => (string) ($entry['address'] ?? $location->city.', '.$location->state),
                'rating_value' => $entry['rating_value'],
                'rating_max' => $entry['rating_value'] !== null ? 5 : null,
                'votes_count' => $entry['votes_count'],
                'is_target' => (bool) $entry['is_target'],
                'result_type' => LocationVisibilityResult::RESULT_TYPE_LOCAL_SEARCH,
                'metadata' => [
                    'source' => 'greplio_demo_synthetic',
                    'metric_source' => 'provider_reported_google_maps_result',
                ],
            ]);
        }

        $snapshot->forceFill(['result_count' => $count])->save();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function competitorPool(string $market): array
    {
        $pools = [
            'austin' => [
                ['business_name' => 'Hill Country Kitchen', 'place_id' => 'demo-place-hill-country-kitchen', 'rating_value' => 4.5, 'votes_count' => 240],
                ['business_name' => 'Lamplight Bistro', 'place_id' => 'demo-place-lamplight-bistro', 'rating_value' => 4.3, 'votes_count' => 190],
                ['business_name' => 'Verde & Vine Café', 'place_id' => 'demo-place-verde-vine-cafe', 'rating_value' => 4.6, 'votes_count' => 170],
                ['business_name' => 'South Congress Table', 'place_id' => 'demo-place-south-congress-table', 'rating_value' => 4.4, 'votes_count' => 150],
                ['business_name' => 'Bluebonnet House', 'place_id' => 'demo-place-bluebonnet-house', 'rating_value' => 4.2, 'votes_count' => 130],
                ['business_name' => 'Eastside Cellar & Kitchen', 'place_id' => 'demo-place-eastside-cellar', 'rating_value' => 4.1, 'votes_count' => 90],
            ],
            'austin_vet' => [
                ['business_name' => 'Cedar Bark Veterinary', 'place_id' => 'demo-place-cedar-bark-vet', 'rating_value' => 4.8, 'votes_count' => 320],
                ['business_name' => 'Lakeside Animal Clinic', 'place_id' => 'demo-place-lakeside-animal', 'rating_value' => 4.7, 'votes_count' => 280],
                ['business_name' => 'Travis Park Pet Care', 'place_id' => 'demo-place-travis-park-pet', 'rating_value' => 4.6, 'votes_count' => 240],
                ['business_name' => 'Barton Hills Vet', 'place_id' => 'demo-place-barton-hills-vet', 'rating_value' => 4.5, 'votes_count' => 210],
                ['business_name' => 'Westlake Animal Hospital', 'place_id' => 'demo-place-westlake-animal', 'rating_value' => 4.4, 'votes_count' => 180],
                ['business_name' => 'Mueller Pet Wellness', 'place_id' => 'demo-place-mueller-pet', 'rating_value' => 4.3, 'votes_count' => 120],
            ],
            'denver' => [
                ['business_name' => 'Mile High Smiles', 'place_id' => 'demo-place-mile-high-smiles', 'rating_value' => 4.8, 'votes_count' => 96],
                ['business_name' => 'Park Street Dental', 'place_id' => 'demo-place-park-street-dental', 'rating_value' => 4.5, 'votes_count' => 88],
                ['business_name' => 'Peak 10 Dentistry', 'place_id' => 'demo-place-peak-10-dentistry', 'rating_value' => 4.4, 'votes_count' => 72],
                ['business_name' => 'Cherry Creek Dental Studio', 'place_id' => 'demo-place-cherry-creek-dental', 'rating_value' => 4.3, 'votes_count' => 60],
                ['business_name' => 'Union Station Dental', 'place_id' => 'demo-place-union-station-dental', 'rating_value' => 4.2, 'votes_count' => 45],
                ['business_name' => 'Highland Family Dentistry', 'place_id' => 'demo-place-highland-dentistry', 'rating_value' => 4.1, 'votes_count' => 30],
            ],
            'portland' => [
                ['business_name' => 'Bridge City Brews', 'place_id' => 'demo-place-bridge-city-brews', 'rating_value' => 4.6, 'votes_count' => 130],
                ['business_name' => 'Terminal Taproom', 'place_id' => 'demo-place-terminal-taproom', 'rating_value' => 4.4, 'votes_count' => 118],
                ['business_name' => 'Willamette Barrel House', 'place_id' => 'demo-place-willamette-barrel', 'rating_value' => 4.5, 'votes_count' => 100],
                ['business_name' => 'Alberta Street Pour', 'place_id' => 'demo-place-alberta-street-pour', 'rating_value' => 4.3, 'votes_count' => 85],
                ['business_name' => 'Hawthorne Hop House', 'place_id' => 'demo-place-hawthorne-hop', 'rating_value' => 4.2, 'votes_count' => 70],
                ['business_name' => 'St Johns Cider & Ale', 'place_id' => 'demo-place-st-johns-cider', 'rating_value' => 4.1, 'votes_count' => 50],
            ],
        ];

        return $pools[$market] ?? $pools['austin'];
    }

    /**
     * @return array{0: float, 1: float}
     */
    private function demoCoordinates(string $city): array
    {
        return match ($city) {
            'Denver' => [39.7392364, -104.990251],
            'Portland' => [45.515232, -122.6783853],
            default => [30.267153, -97.7430608],
        };
    }

    private function marketName(string $city): string
    {
        return match ($city) {
            'Denver' => 'Denver, Colorado, United States',
            'Portland' => 'Portland, Oregon, United States',
            default => 'Austin, Texas, United States',
        };
    }

    /**
     * Step 21A.1 — durable Issue -> Action -> Outcome sample state.
     *
     * Fern & Ember shows a current prepared action (open operational task for
     * the recurring wait/service theme). Aster Lane shows a completed action
     * whose linked issue is resolved and stable, so the real Outcome history
     * can render an action -> follow-up -> outcome chain.
     */
    private function outcomeHistory(Location $location, string $story): void
    {
        if ($story === 'critical_unanswered_review') {
            $this->openIssueWithAction($location, 'wait_time');

            return;
        }

        if ($story === 'strong_performer') {
            $this->resolvedIssueWithCompletedAction($location);
        }
    }

    private function openIssueWithAction(Location $location, string $issueType): void
    {
        $issue = BusinessIssue::query()->updateOrCreate([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'issue_key' => 'theme:'.$issueType,
        ], [
            'issue_type' => $issueType,
            'title' => 'Wait time complaints',
            'summary' => 'Synthetic sample: recurring wait/service timing mentions appear in recent sample reviews. Demo data only.',
            'source_type' => 'review_theme',
            'severity' => 'high',
            'status' => BusinessIssue::STATUS_ACTION_PREPARED,
            'evidence_count' => 2,
            'current_period_count' => 2,
            'previous_period_count' => 1,
            'first_observed_at' => now()->subDays(21),
            'last_observed_at' => now()->subDays(2),
            'metadata' => [
                'demo' => true,
                'source' => 'greplio_demo_synthetic',
                'theme' => $issueType,
                'cross_source_status' => 'single_source',
            ],
            'evidence_sources' => ['google' => 2],
        ]);

        $task = $this->issueTask($issue, ReputationTaskStatus::OPEN, null, now()->addDays(3));
        if ($issue->action_resource_id === null || ! ReputationTask::query()->whereKey($issue->action_resource_id)->exists()) {
            $issue->forceFill([
                'action_resource_type' => 'reputation_task',
                'action_resource_id' => $task->id,
                'action_prepared_at' => now()->subDays(1),
                'action_status' => BusinessIssue::ACTION_NOT_STARTED,
            ])->save();
        }
    }

    private function resolvedIssueWithCompletedAction(Location $location): void
    {
        $issue = BusinessIssue::query()->updateOrCreate([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'issue_key' => 'theme:wait_time',
        ], [
            'issue_type' => 'wait_time',
            'title' => 'Wait time complaints',
            'summary' => 'Synthetic sample: older wait-time mentions were addressed with a documented operational change. Demo data only.',
            'source_type' => 'review_theme',
            'severity' => 'medium',
            'status' => BusinessIssue::STATUS_RESOLVED,
            'evidence_count' => 2,
            'current_period_count' => 0,
            'previous_period_count' => 2,
            'first_observed_at' => now()->subDays(105),
            'last_observed_at' => now()->subDays(70),
            'resolved_at' => now()->subDays(60),
            'action_status' => BusinessIssue::ACTION_COMPLETED,
            'outcome_state' => BusinessIssue::OUTCOME_NOT_RECURRING,
            'outcome_metric' => 'wait_time_mentions_last_30d',
            'baseline_value' => 2,
            'current_value' => 0,
            'outcome_observed_at' => now()->subDays(30),
            'metadata' => [
                'demo' => true,
                'source' => 'greplio_demo_synthetic',
                'theme' => 'wait_time',
                'cross_source_status' => 'single_source',
            ],
            'evidence_sources' => ['google' => 2],
        ]);

        $task = $this->issueTask($issue, ReputationTaskStatus::COMPLETED, now()->subDays(66), now()->subDays(64));
        if ($issue->action_resource_id === null || ! ReputationTask::query()->whereKey($issue->action_resource_id)->exists()) {
            $issue->forceFill([
                'action_resource_type' => 'reputation_task',
                'action_resource_id' => $task->id,
                'action_prepared_at' => now()->subDays(75),
            ])->save();
        }
    }

    private function issueTask(
        BusinessIssue $issue,
        string $status,
        ?Carbon $completedAt,
        ?Carbon $dueAt,
    ): ReputationTask {
        $template = app(GreplioOperationsActionService::class)->templateFor((string) $issue->issue_type);
        $title = (string) ($template['completion_criterion'] ?? 'Document one operational change for the recurring customer theme.');
        $description = (string) ($template['instructions'] ?? 'Investigate the recurring customer theme and document one concrete change.');

        return ReputationTask::query()->updateOrCreate([
            'tenant_id' => $issue->tenant_id,
            'location_id' => $issue->location_id,
            'source_key' => 'greplio-demo:issue-'.$issue->id.'-'.$status,
        ], [
            'business_issue_id' => $issue->id,
            'task_type' => ReputationTaskType::INVESTIGATE_RECURRING_ISSUE,
            'action_type' => $template['action_type'] ?? GreplioOperationsActionType::GENERAL_OPERATIONAL_REVIEW,
            'status' => $status,
            'title' => $title,
            'description' => $description,
            'due_at' => $dueAt,
            'started_at' => $completedAt !== null ? $completedAt->copy()->subDays(3) : null,
            'completed_at' => $completedAt,
            'source' => 'business_issue',
            'prepared_by' => GreplioOperationsActionService::PREPARED_BY,
            'source_manager' => 'business_issues',
            'completion_note' => $completedAt !== null
                ? 'Synthetic sample completion note: one documented operational change was recorded. Demo data only.'
                : null,
            'metadata' => [
                'demo' => true,
                'source' => 'greplio_demo_synthetic',
                'issue_id' => (int) $issue->id,
                'issue_type' => (string) $issue->issue_type,
                'manager_reason' => 'Recurring negative review theme requiring an operational response (synthetic sample).',
                'completion_criterion' => $template['completion_criterion'] ?? $title,
            ],
        ]);
    }

    /**
     * Small in-app-only notification history so the demo notification
     * surface shows useful categories. No external channel is ever seeded and
     * no notification is sent.
     */
    private function demoNotifications(
        Tenant $tenant,
        User $user,
        ?Location $fernEmber,
        ?Location $cedarline,
    ): void {
        $criticalReview = $fernEmber === null
            ? null
            : Review::query()
                ->where('tenant_id', $tenant->id)
                ->where('location_id', $fernEmber->id)
                ->where('external_review_id', 'like', '%-0')
                ->where('is_risky', true)
                ->first();
        $draft = $criticalReview === null
            ? null
            : ReviewReplyDraft::query()
                ->where('tenant_id', $tenant->id)
                ->where('review_id', $criticalReview->id)
                ->first();

        if ($fernEmber !== null && $criticalReview !== null) {
            $this->demoAlert(
                $tenant,
                $user,
                $fernEmber,
                [
                    'alert_type' => GreplioAlertType::RISKY_REVIEW_DETECTED,
                    'severity' => GreplioAlertSeverity::CRITICAL,
                    'status' => GreplioAlertStatus::PENDING,
                    'review_id' => $criticalReview->id,
                    'title' => 'Critical review needs your reply',
                    'message' => 'Sample alert: a critical review is unanswered and a reply draft is ready for your review.',
                    'metadata' => [
                        'risk_level' => 'high',
                        'risk_score' => 9,
                        'sentiment' => 'negative',
                        'complaint_categories' => ['wait_time', 'service'],
                        'recommended_action' => 'reply_and_investigate',
                    ],
                ],
                readAt: null,
            );
        }

        if ($draft !== null) {
            $this->demoAlert(
                $tenant,
                $user,
                $fernEmber,
                [
                    'alert_type' => GreplioAlertType::REPLY_DRAFT_NEEDS_APPROVAL,
                    'severity' => GreplioAlertSeverity::WARNING,
                    'status' => GreplioAlertStatus::PENDING,
                    'review_reply_draft_id' => $draft->id,
                    'title' => 'Prepared reply awaits approval',
                    'message' => 'Sample alert: Greplio prepared a reply draft that is waiting for a human to review and approve.',
                    'metadata' => ['demo' => true, 'source' => 'greplio_demo_synthetic'],
                ],
                readAt: null,
            );
        }

        if ($cedarline !== null) {
            $this->demoAlert(
                $tenant,
                $user,
                $cedarline,
                [
                    'alert_type' => GreplioAlertType::PROFILE_ISSUE,
                    'severity' => GreplioAlertSeverity::WARNING,
                    'status' => GreplioAlertStatus::PENDING,
                    'title' => 'Google profile is missing details',
                    'message' => 'Sample alert: the profile is missing a phone number and website.',
                    'metadata' => ['demo' => true, 'source' => 'greplio_demo_synthetic', 'missing_fields' => ['phone', 'website']],
                ],
                readAt: now()->subDay(),
            );
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function demoAlert(
        Tenant $tenant,
        User $user,
        ?Location $location,
        array $data,
        ?Carbon $readAt,
    ): void {
        $alertKey = 'greplio-demo-'.($data['alert_type'] ?? 'alert').'-'.$tenant->id.'-'.($location?->id ?? 'tenant');
        $alert = GreplioAlert::query()->updateOrCreate([
            'tenant_id' => $tenant->id,
            'alert_key' => $alertKey,
        ], [
            'location_id' => $location?->id,
            'review_id' => $data['review_id'] ?? null,
            'review_reply_draft_id' => $data['review_reply_draft_id'] ?? null,
            'alert_type' => (string) $data['alert_type'],
            'status' => (string) $data['status'],
            'severity' => (string) $data['severity'],
            'title' => (string) $data['title'],
            'message' => $data['message'] ?? null,
            'metadata' => array_merge(['source' => 'greplio_demo_synthetic'], (array) ($data['metadata'] ?? [])),
        ]);

        AlertNotificationDelivery::query()->updateOrCreate([
            'tenant_id' => $tenant->id,
            'greplio_alert_id' => $alert->id,
            'channel' => AlertNotificationChannel::IN_APP,
            'user_id' => $user->id,
        ], [
            'status' => AlertNotificationDeliveryStatus::SENT,
            'sent_at' => now()->subHours(2),
            'read_at' => $readAt,
            'metadata' => [
                'source' => 'greplio_demo_synthetic',
                'reason' => 'Demo in-app history only; no external channel was used.',
            ],
        ]);
    }
}
