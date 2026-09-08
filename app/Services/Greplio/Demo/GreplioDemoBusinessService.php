<?php

namespace App\Services\Greplio\Demo;

use App\Constants\LocationStatus;
use App\Constants\ReviewReplyDraftStatus;
use App\Constants\ReviewSentiment;
use App\Constants\ReviewSyncStatus;
use App\Constants\TenancyPermissionConstants;
use App\Models\BusinessProfileSnapshot;
use App\Models\Location;
use App\Models\LocationSeoSuggestion;
use App\Models\Permission;
use App\Models\Review;
use App\Models\ReviewReplyDraft;
use App\Models\ReviewSyncRun;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\User;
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
                $this->seedPortfolio($tenant);
            }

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

    private function seedPortfolio(Tenant $tenant): void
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

        foreach ($portfolio as $index => $data) {
            $location = $this->location($tenant, $data, $index);
            $this->snapshot($location, $data);
            $this->reviews($location, $data, $index);
            $this->syncRun($location);
            if ($data['story'] === 'prepared_post') {
                $this->preparedPost($location);
            }
        }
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
                'review_text' => $this->reviewCopy($data['story'], (int) $rating),
                'original_language' => 'en',
                'reviewed_at' => now()->subDays(max(0, $reviewIndex * 9 + 1))->setTime(12, 0),
                'is_answered' => $isCritical ? false : true,
                'owner_replied_at' => $isCritical ? null : now()->subDays(max(0, $reviewIndex * 8)),
                'has_owner_answer' => ! $isCritical,
                'sentiment' => (int) $rating >= 4 ? ReviewSentiment::POSITIVE : ((int) $rating === 3 ? ReviewSentiment::NEUTRAL : ReviewSentiment::NEGATIVE),
                'is_risky' => $isCritical,
                'risk_score' => $isCritical ? 9 : null,
                'synced_at' => now()->subHours(1),
                'raw_payload' => ['source' => 'greplio_demo_synthetic'],
            ]);

            if ($isCritical) {
                $this->replyDraft($review);
            }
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

    private function reviewCopy(string $story, int $rating): string
    {
        if ($story === 'critical_unanswered_review' && $rating <= 2) {
            return 'Synthetic sample review: we waited much longer than expected and no one explained the delay. Sample data for the Greplio demo only.';
        }
        if ($rating >= 5) {
            return 'Synthetic sample review: welcoming team and a great experience from start to finish.';
        }
        if ($rating === 4) {
            return 'Synthetic sample review: really good experience — would come back again.';
        }

        return 'Synthetic sample review: decent overall, but the wait was longer than expected.';
    }
}
