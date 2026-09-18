<?php

namespace Database\Factories;

use App\Constants\GoogleProfileHealthIssueStatus;
use App\Constants\GoogleProfileManager;
use App\Models\GoogleProfileHealthIssue;
use App\Models\Location;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<GoogleProfileHealthIssue>
 */
class GoogleProfileHealthIssueFactory extends Factory
{
    protected $model = GoogleProfileHealthIssue::class;

    public function definition(): array
    {
        return [
            'tenant_id' => fn (array $attributes) => Location::query()->whereKey($attributes['location_id'])->value('tenant_id'),
            'location_id' => Location::factory(),
            'issue_key' => 'missing_phone',
            'issue_role' => GoogleProfileHealthIssue::ROLE_FIX_FIRST,
            'priority' => GoogleProfileManager::PRIORITY_FIX_FIRST,
            'title' => 'Add a phone number',
            'why_it_matters' => 'Your profile has no phone number, so customers cannot call directly from Google.',
            'how_to_fix_summary' => 'Add the business phone number to your Google Business Profile.',
            'how_to_fix_steps' => [
                'Open your Google Business Profile and choose Edit profile.',
                'Go to Contact and enter the correct business phone number.',
                'Save the change and check that the number rings.',
            ],
            'how_to_fix_source' => 'playbook-fix-path:test',
            'action_capability' => GoogleProfileManager::CAPABILITY_OPEN_GOOGLE,
            'action_type' => 'customer_edit_in_google',
            'status' => GoogleProfileHealthIssueStatus::NEEDS_ACTION,
            'condition_signature' => hash('sha256', 'test-condition'),
            'verification' => [
                'result' => 'still_present',
                'exists' => true,
                'source' => 'verified_profile.phone',
                'trust' => 'high',
                'detail' => 'No phone number is published on the profile.',
                'checked_at' => now()->toIso8601String(),
            ],
            'first_detected_at' => now()->subDays(3),
            'last_detected_at' => now(),
            'last_verified_at' => now(),
        ];
    }

    public function forLocation(Location $location, string $issueKey = 'missing_phone'): static
    {
        return $this->state(fn (): array => [
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'issue_key' => $issueKey,
        ]);
    }
}
