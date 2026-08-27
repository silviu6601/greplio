<?php

namespace App\Services\Greplio;

use App\Models\Location;
use App\Models\LocationSeoSnapshot;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\Access\LocationAccessService;
use App\Services\Greplio\LocationSeoSuggestions\ProfileFieldNormalizer;
use Illuminate\Support\Collection;

/**
 * Google Business Profile health diagnostics.
 *
 * Every issue is derived from the latest stored LocationSeoSnapshot for an
 * accessible location. Greplio never invents health problems: a location
 * without a snapshot produces no issues, and unknown field values produce no
 * claims. Health signals (missing hours, missing phone, no recent post) are
 * DIAGNOSTIC and are never converted into content post ideas by this service.
 */
class GoogleProfileHealthService
{
    public const ACTION_FIX_IN_GOOGLE = 'fix_in_google';

    public const ACTION_ADD_PHOTOS = 'add_photos';

    public const ACTION_CREATE_GOOGLE_POST = 'create_google_post';

    public const PHOTO_MINIMUM = 5;

    public const CADENCE_DAYS_THRESHOLD = 45;

    public const COMPLETENESS_THRESHOLD = 70;

    public function __construct(
        private readonly LocationAccessService $locationAccess,
    ) {}

    /**
     * @return Collection<int, array{location_id: int, location_name: string, code: string, title: string, why: string, action: string, action_type: string}>
     */
    public function issuesForTenant(int $tenantId, ?User $user = null, ?Tenant $tenant = null): Collection
    {
        $locations = Location::query()
            ->where('tenant_id', $tenantId)
            ->when($user !== null && $tenant !== null, function ($query) use ($user, $tenant): void {
                $accessible = $this->locationAccess->accessibleLocationIds($user, $tenant);
                $query->whereIn('id', $accessible->isEmpty() ? [0] : $accessible);
            })
            ->orderBy('name')
            ->get(['id', 'tenant_id', 'name']);

        $issues = [];

        foreach ($locations as $location) {
            $snapshot = LocationSeoSnapshot::query()
                ->where('tenant_id', $location->tenant_id)
                ->where('location_id', $location->id)
                ->latest('synced_at')
                ->first();

            if ($snapshot === null) {
                continue;
            }

            $issues = array_merge($issues, $this->issuesForSnapshot($location, $snapshot));
        }

        return collect($issues);
    }

    /**
     * @return array<int, array{location_id: int, location_name: string, code: string, title: string, why: string, action: string, action_type: string}>
     */
    private function issuesForSnapshot(Location $location, LocationSeoSnapshot $snapshot): array
    {
        $issues = [];
        $hasSpecificIssue = false;

        foreach (($snapshot->missing_profile_fields ?? []) as $field) {
            $isVisualField = in_array($field, ['photos', 'photo', 'logo', 'main_image', 'main image'], true);
            $isLogo = in_array($field, ['logo'], true);

            $issues[] = $this->issue($location, [
                'code' => str('missing_'.$field)->replace('_', '-')->toString(),
                'title' => $this->missingFieldTitle((string) $field),
                'why' => __('Missing profile data can reduce customer confidence and local search quality.'),
                'action' => $isLogo ? __('Add logo') : ($isVisualField ? __('Add photos') : __('Fix in Google')),
                'action_type' => $isVisualField ? self::ACTION_ADD_PHOTOS : self::ACTION_FIX_IN_GOOGLE,
            ]);
            $hasSpecificIssue = true;
        }

        if ($snapshot->total_photos !== null && (int) $snapshot->total_photos < self::PHOTO_MINIMUM) {
            $issues[] = $this->issue($location, [
                'code' => 'photos_low',
                'title' => __('Add current photos'),
                'why' => __('Photos increase customer engagement and trust.'),
                'action' => __('Add photos'),
                'action_type' => self::ACTION_ADD_PHOTOS,
            ]);
            $hasSpecificIssue = true;
        }

        if ($snapshot->main_image_present === false) {
            $issues[] = $this->issue($location, [
                'code' => 'main_image_missing',
                'title' => __('Add a main image'),
                'why' => __('A main image helps customers recognize your business.'),
                'action' => __('Add photos'),
                'action_type' => self::ACTION_ADD_PHOTOS,
            ]);
            $hasSpecificIssue = true;
        }

        if ($snapshot->logo_present === false) {
            $issues[] = $this->issue($location, [
                'code' => 'logo_missing',
                'title' => __('Add a logo'),
                'why' => __('A logo makes your profile easy to identify.'),
                'action' => __('Add logo'),
                'action_type' => self::ACTION_ADD_PHOTOS,
            ]);
            $hasSpecificIssue = true;
        }

        if (($snapshot->posts_count ?? null) === 0) {
            $issues[] = $this->issue($location, [
                'code' => 'no_google_posts',
                'title' => __('No Google posts yet'),
                'why' => __('A current post keeps your profile active and useful.'),
                'action' => __('Publish a current business update'),
                'action_type' => self::ACTION_CREATE_GOOGLE_POST,
            ]);
        } else {
            $daysSinceLatestPost = $snapshot->effectiveDaysSinceLatestPost();

            if ($daysSinceLatestPost !== null && $daysSinceLatestPost >= self::CADENCE_DAYS_THRESHOLD) {
                $issues[] = $this->issue($location, [
                    'code' => 'no_recent_google_post',
                    'title' => __('No Google post in :days days', ['days' => $daysSinceLatestPost]),
                    'why' => __('A current post keeps your profile active and useful.'),
                    'action' => __('Publish a current business update'),
                    'action_type' => self::ACTION_CREATE_GOOGLE_POST,
                ]);
            }
        }

        // Generic "Profile information incomplete" is redundant when specific
        // grounded issues (missing fields, photos, logo) already explain the
        // incompleteness. It is emitted only when it is the sole signal.
        if (! $hasSpecificIssue
            && $snapshot->profile_completeness_score !== null
            && (int) $snapshot->profile_completeness_score < self::COMPLETENESS_THRESHOLD) {
            $issues[] = $this->issue($location, [
                'code' => 'profile_completeness',
                'title' => __('Profile information incomplete'),
                'why' => __('Incomplete profiles rank lower in local search.'),
                'action' => __('Fix in Google'),
                'action_type' => self::ACTION_FIX_IN_GOOGLE,
            ]);
        }

        return $issues;
    }

    /**
     * @param  array{code: string, title: string, why: string, action: string, action_type: string}  $data
     * @return array{location_id: int, location_name: string, code: string, title: string, why: string, action: string, action_type: string}
     */
    private function issue(Location $location, array $data): array
    {
        return [
            'location_id' => (int) $location->id,
            'location_name' => (string) $location->name,
            'code' => $data['code'],
            'title' => $data['title'],
            'why' => $data['why'],
            'action' => $data['action'],
            'action_type' => $data['action_type'],
        ];
    }

    private function missingFieldTitle(string $field): string
    {
        return match ($field) {
            'website' => __('Website missing'),
            'phone' => __('Phone number missing'),
            'business_hours', 'hours' => __('Missing business hours'),
            'address' => __('Address missing'),
            'business_description', 'description' => __('Business description missing'),
            'business_categories', 'category' => __('Category or details incomplete'),
            'logo' => __('Logo missing'),
            'photos', 'photo' => __('Add current photos'),
            default => __('Missing :field', ['field' => ProfileFieldNormalizer::fieldName($field)]),
        };
    }
}
